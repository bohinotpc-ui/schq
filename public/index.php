<?php
declare(strict_types=1);
require __DIR__.'/../src/queue.php';

header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; connect-src 'self' http://127.0.0.1:8765; frame-ancestors 'none'; base-uri 'none'; form-action 'self'");

session_name('SCHQ');
session_set_cookie_params(['httponly'=>true,'secure'=>env('APP_SECURE','1')==='1','samesite'=>'Strict']);
ini_set('session.use_strict_mode','1');
session_start();
$_SESSION['csrf'] ??= bin2hex(random_bytes(32));
if (!empty($_SESSION['uid'])) {
    $idle=max(5,(int)env('SESSION_IDLE_MINUTES','30'))*60;
    if (($_SESSION['seen'] ?? 0)+$idle < time()) {
        session_regenerate_id(true);
        $_SESSION=['csrf'=>bin2hex(random_bytes(32)),'flash'=>'หมดเวลาใช้งานเนื่องจากไม่มีการทำรายการ กรุณาเข้าสู่ระบบใหม่'];
    } elseif (($_GET['p'] ?? '')!=='pulse' && !isset($_GET['auto'])) {
        $_SESSION['seen']=time();
    }
}

function h(mixed $value): string { return htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
function page(string $title, callable $body): void {
    echo '<!doctype html><html lang="th"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>'.h($title).'</title><link rel="stylesheet" href="style.css"><script src="app.js" defer></script><body><header><a href="./">SCHQ <span>ระบบคิวสถานพยาบาล</span></a><nav><a href="?p=display">จอเรียกคิว</a><a href="?p=staff">เจ้าหน้าที่</a></nav></header><main><h1>'.h($title).'</h1>';
    if (isset($_SESSION['flash'])) { echo '<p role="status">'.h($_SESSION['flash']).'</p>'; unset($_SESSION['flash']); }
    $body();
    echo '</main></body></html>';
}
function form(string $action): void {
    echo '<form method="post"><input type="hidden" name="csrf" value="'.h($_SESSION['csrf']).'"><input type="hidden" name="action" value="'.h($action).'">';
}
function hidden(string $name,mixed $value): void {
    echo '<input type="hidden" name="'.h($name).'" value="'.h($value).'">';
}
function button(string $label): void { echo '<button>'.h($label).'</button></form>'; }
function options(array $rows,string $key='id',string $label='name'): void {
    foreach ($rows as $row) echo '<option value="'.h($row[$key]).'">'.h($row[$label]).'</option>';
}
function table(array $rows,array $columns): void {
    echo '<div class="scroll"><table><thead><tr>';
    foreach($columns as $name) echo '<th>'.h($name).'</th>';
    echo '</tr></thead><tbody>';
    foreach($rows as $row) {
        echo '<tr>';
        foreach($columns as $key=>$name) echo '<td>'.h($row[$key] ?? '').'</td>';
        echo '</tr>';
    }
    echo '</tbody></table></div>';
}
function authed(array $roles): array {
    $user = sql('SELECT id,username,role FROM users WHERE id=? AND enabled=1',[$_SESSION['uid'] ?? 0])->fetch();
    if (!$user || !in_array($user['role'],$roles,true)) throw new Problem('กรุณาเข้าสู่ระบบด้วยบัญชีที่ได้รับสิทธิ์',403);
    return $user;
}
function redirect(string $target): never { header('Location: '.$target,true,303); exit; }
function integer(string $key): int { return filter_input(INPUT_POST,$key,FILTER_VALIDATE_INT) ?: 0; }
function jsonOut(array $value): never {
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode($value,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
    exit;
}
function cardChallenge(): ?array {
    if (strlen(env('BRIDGE_KEY'))<32) return null;
    $nonce = bin2hex(random_bytes(24));
    $expires = time()+90;
    $_SESSION['card'] = [$nonce,$expires];
    return ['nonce'=>$nonce,'expires'=>$expires,'signature'=>hash_hmac('sha256',"challenge|$nonce|$expires",env('BRIDGE_KEY'))];
}
function requireDemo(): void {
    if (env('APP_DEMO','1') !== '1') throw new Problem('ชุดนี้เปิดให้ใช้เฉพาะข้อมูลจำลอง',503);
}
function statusName(string $state): string {
    return ['waiting'=>'รอเรียก','called'=>'กำลังเรียก','serving'=>'กำลังให้บริการ','held'=>'พักคิว',
        'done'=>'เสร็จสิ้น','emergency'=>'เจ้าหน้าที่รับช่วงแล้ว','transferred'=>'ส่งต่อ','cancelled'=>'ปิดคิวค้าง'][$state];
}
function ticketUrl(string $token): string {
    $base=env('APP_URL','http://localhost:8080');
    if (!filter_var($base,FILTER_VALIDATE_URL) || !preg_match('~^https?://~',$base) || strpbrk($base,'?#')!==false)
        throw new RuntimeException('Invalid APP_URL');
    return rtrim($base,'/').'/?p=status#'.$token;
}
try {
    $p = is_string($_GET['p'] ?? null) ? $_GET['p'] : 'kiosk';
    if ($p==='health') {
        session_write_close();
        sql('SELECT 1 FROM queue_mutex WHERE id=1')->fetchColumn() || throw new RuntimeException('Missing schema');
        jsonOut(['ok'=>true]);
    }
    requireDemo();
    if ($_SERVER['REQUEST_METHOD']==='POST') {
        if (!hash_equals($_SESSION['csrf'],(string)($_POST['csrf'] ?? ''))) throw new Problem('หมดเวลาทำรายการ กรุณาโหลดหน้าใหม่',403);
        $action = (string)($_POST['action'] ?? '');
        if ($action==='login') {
            throttle('login',12);
            $username = trim((string)($_POST['username'] ?? ''));
            $candidate = sql('SELECT * FROM users WHERE username=? AND enabled=1',[$username])->fetch();
            $hash = $candidate['password_hash'] ?? '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.';
            if (!password_verify((string)($_POST['password'] ?? ''),$hash) || !$candidate)
                throw new Problem('ชื่อบัญชีหรือรหัสผ่านไม่ถูกต้อง',403);
            session_regenerate_id(true);
            $_SESSION = ['uid'=>(int)$candidate['id'],'csrf'=>bin2hex(random_bytes(32)),'seen'=>time()];
            audit((int)$candidate['id'],'login',null);
            redirect('?p=staff');
        }
        if ($action==='logout') {
            $_SESSION=[];
            session_destroy();
            redirect('./');
        }
        if ($action==='issue') {
            $request=(string)($_POST['request'] ?? '');
            if ($request!=='' && $request===($_SESSION['issued_request'] ?? null) && isset($_SESSION['print'])) redirect('?p=print');
            if ($request==='' || $request!==($_SESSION['issue_request'] ?? null))
                throw new Problem('กรุณาเปิดหน้ารับคิวใหม่',409);
            if (!is_file(__DIR__.'/../vendor/autoload.php')) throw new Problem('ยังไม่ได้ติดตั้งส่วนสร้าง QR Code',503);
            ticketUrl('');
            throttle('issue',30);
            $registration=(string)($_POST['registration'] ?? '');
            $reference=null;
            if (!in_array($registration,['walkin','existing','new','card'],true)) throw new Problem('เลือกวิธีลงทะเบียน');
            if ($registration==='existing') {
                $reference=(string)($_POST['reference'] ?? '');
                if (!in_array($reference,['DEMO001','DEMO002','DEMO003'],true)) throw new Problem('เลือก HN จำลองจากรายการ');
            }
            if ($registration==='new') $reference='DEMO-'.strtoupper(bin2hex(random_bytes(5)));
            if ($registration==='card') {
                [$nonce,$expires]=$_SESSION['card'] ?? ['',0];
                $key=env('BRIDGE_KEY');
                if (strlen($key)<32 || $expires<time() || !hash_equals(hash_hmac('sha256',"present|$nonce|$expires",$key),(string)($_POST['proof'] ?? '')))
                    throw new Problem('ยืนยันบัตรไม่ได้ กรุณาลองใหม่หรือเลือกรับคิวทั่วไป');
            }
            $ticket=transaction(function () use ($registration,$reference) {
                $ticket=createTicket(integer('service'),$registration,$reference);
                audit(null,'issue',$ticket['id'],['registration'=>$registration]);
                return $ticket;
            });
            $_SESSION['issued_request']=$request;
            unset($_SESSION['card'],$_SESSION['issue_request']);
            $_SESSION['print']=$ticket;
            redirect('?p=print');
        }
        if ($action==='status' || $action==='rate') {
            throttle('status',90);
            $ticket=ticketByToken((string)($_POST['token'] ?? ''));
            if ($action==='rate') {
                $score=integer('score');
                if ($ticket['state']!=='done' || $score<1 || $score>5) throw new Problem('ประเมินได้หลังจบการบริการ');
                sql('INSERT INTO ratings(ticket_id,score) VALUES(?,?) ON DUPLICATE KEY UPDATE ticket_id=ratings.ticket_id',[$ticket['id'],$score]);
            }
            $service=sql('SELECT code,minutes FROM services WHERE id=?',[$ticket['service_id']])->fetch();
            $counter=in_array($ticket['state'],['called','serving'],true) ? sql('SELECT name FROM counters WHERE id=?',[$ticket['counter_id']])->fetchColumn() : null;
            jsonOut(['label'=>numberLabel($ticket+$service),'state'=>statusName($ticket['state']),'counter'=>$counter,
                'canRate'=>$ticket['state']==='done' && !sql('SELECT 1 FROM ratings WHERE ticket_id=?',[$ticket['id']])->fetchColumn()]
                +estimate($ticket,(int)$service['minutes']));
        }
        $user=authed(['staff','triage','admin']);
        $uid=(int)$user['id'];
        if ($action==='call') {
            if ($user['role']!=='staff') throw new Problem('สงวนสำหรับเจ้าหน้าที่ช่องบริการ',403);
            callNext($uid,integer('counter'),integer('service'));
        } elseif ($action==='catalog') {
            if ($user['role']!=='admin') throw new Problem('สงวนสำหรับผู้ดูแล',403);
            require __DIR__.'/../src/admin.php';
            updateCatalog($uid);
        } else {
            $result=moveTicket($uid,$user['role'],integer('id'),$action,integer('value'));
            if (isset($result['label'])) $_SESSION['flash']='ส่งต่อเป็นคิว '.$result['label'];
        }
        $_SESSION['flash'] ??= 'บันทึกรายการแล้ว';
        redirect('?p=staff');
    }
    if ($p==='pulse') {
        authed(['staff','triage','admin']);
        session_write_close();
        jsonOut(['sig'=>(int)sql('SELECT COALESCE(MAX(id),0) FROM audit')->fetchColumn()]);
    }
    if ($p==='report') {
        $user=authed(['admin']);
        session_write_close();
        require __DIR__.'/../src/admin.php';
        reportCsv(reportDay());
    }
    if ($p==='events') {
        session_write_close();
        $after=max(0,filter_input(INPUT_GET,'after',FILTER_VALIDATE_INT) ?: 0);
        $active=sql("SELECT s.code,t.number,c.name FROM tickets t JOIN services s ON s.id=t.service_id
            JOIN counters c ON c.id=t.active_counter ORDER BY c.id")->fetchAll();
        $latest=(int)sql('SELECT COALESCE(MAX(id),0) FROM announcements')->fetchColumn();
        $events=isset($_GET['after']) ? sql("SELECT a.id,s.code,t.number,c.name FROM announcements a
            JOIN tickets t ON t.id=a.ticket_id JOIN services s ON s.id=t.service_id JOIN counters c ON c.id=a.counter_id
            WHERE a.id>? AND a.id<=? AND a.created_at>=NOW()-INTERVAL 90 SECOND AND t.active_counter=a.counter_id
            AND t.state='called' ORDER BY a.id LIMIT 50",[$after,$latest])->fetchAll() : [];
        $recent=[];
        foreach (sql("SELECT a.ticket_id,s.code,t.number,c.name,DATE_FORMAT(a.created_at,'%H:%i') time FROM announcements a
            JOIN tickets t ON t.id=a.ticket_id JOIN services s ON s.id=t.service_id JOIN counters c ON c.id=a.counter_id
            WHERE a.created_at>=CURRENT_DATE AND (t.active_counter IS NULL OR t.active_counter<>a.counter_id)
            ORDER BY a.id DESC LIMIT 40")->fetchAll() as $row) {
            if (isset($recent[$row['ticket_id']])) continue;
            $recent[$row['ticket_id']]=['code'=>$row['code'],'number'=>$row['number'],'name'=>$row['name'],'time'=>$row['time']];
            if (count($recent)===6) break;
        }
        jsonOut(['active'=>$active,'events'=>$events,'recent'=>array_values($recent),
            'cursor'=>count($events)===50 ? (int)end($events)['id'] : max($after,$latest)]);
    }
    if ($p==='display') {
        page('คิวที่กำลังให้บริการ',function () {
            echo '<section id="display"><div class="bar"><button id="voice" type="button">เปิดเสียงประกาศ</button><button id="fullscreen" type="button">เต็มจอ</button><strong id="clock"></strong></div>'
                .'<p id="connection" role="status"></p><div id="boards" class="grid"></div>'
                .'<h2>เรียกไปแล้วล่าสุด</h2><ol id="recent" class="recent"></ol></section>';
        });
    } elseif ($p==='status') {
        page('ตรวจสอบสถานะคิว',function () {
            echo '<section id="status" data-csrf="'.h($_SESSION['csrf']).'"><p id="queue-state" aria-live="polite">กำลังตรวจสอบคิว</p><form id="rating" hidden><label>ความพึงพอใจ <select name="score">';
            options(array_map(fn($n)=>['id'=>$n,'name'=>$n],range(1,5)));
            echo '</select></label><button>ส่งคะแนน</button></form></section>';
        });
    } elseif ($p==='print') {
        $ticket=$_SESSION['print'] ?? null;
        if (!$ticket) redirect('./');
        $url=ticketUrl($ticket['token']);
        $autoload=__DIR__.'/../vendor/autoload.php';
        if (!is_file($autoload)) throw new Problem('ยังไม่ได้ติดตั้งส่วนสร้าง QR Code',503);
        require $autoload;
        $qr=(new chillerlan\QRCode\QRCode())->render($url);
        $row=sql('SELECT t.*,s.name,s.minutes FROM tickets t JOIN services s ON s.id=t.service_id WHERE t.id=?',[$ticket['id']])->fetch();
        $wait=$row ? estimate($row,(int)$row['minutes']) : ['ahead'=>null,'eta'=>null];
        $return=max(10,(int)env('KIOSK_RETURN_SECONDS','30'));
        page('บัตรคิว',function () use ($ticket,$url,$qr,$row,$wait,$return) {
            echo '<section class="receipt" data-return="'.$return.'" data-autoprint="'.(env('KIOSK_AUTOPRINT','0')==='1' ? '1' : '0').'">';
            if ($row) echo '<p class="service-name">'.h($row['name']).'</p>';
            echo '<p class="number">'.h($ticket['label']).'</p>';
            if ($wait['ahead']!==null) echo '<p>คิวก่อนหน้า '.h($wait['ahead']).' คิว'.($wait['eta'] ? ' · รอประมาณ '.h($wait['eta']).' นาที' : '').'</p>';
            echo '<img alt="QR สำหรับตรวจสอบคิว" width="170" height="170" src="'.h($qr).'"><p>สแกนเพื่อติดตามคิวทางมือถือ</p><p><a href="'.h($url).'">ตรวจสอบสถานะคิว</a></p>';
            if ($row) echo '<p class="small">ออกบัตร '.h(thaiDateTime($row['created_at'])).' · ข้อมูลจำลอง</p>';
            echo '</section><div class="no-print"><button type="button" id="print">พิมพ์บัตรคิว</button> <a href="./">กลับหน้ารับคิว</a> <span id="return-note"></span></div>';
        });
    } elseif ($p==='staff') {
        require __DIR__.'/../src/staff.php';
        staffPage();
    } else {
        $services=sql("SELECT s.id,s.name,(SELECT COUNT(*) FROM tickets t WHERE t.service_id=s.id AND t.day=CURRENT_DATE AND t.state='waiting') waiting
            FROM services s WHERE s.enabled=1 AND EXISTS
            (SELECT 1 FROM counter_services m JOIN counters c ON c.id=m.counter_id AND c.enabled=1 WHERE m.service_id=s.id) ORDER BY s.code")->fetchAll();
        $bridge=cardChallenge();
        unset($_SESSION['print'],$_SESSION['issued_request']);
        $_SESSION['issue_request']=bin2hex(random_bytes(24));
        page('รับบัตรคิว',function () use ($services,$bridge) {
            echo '<p class="urgent">กรณีฉุกเฉิน กรุณาแจ้งเจ้าหน้าที่ทันที</p><p>ระบบสาธิต ใช้ข้อมูลจำลองเท่านั้น</p>';
            form('issue'); hidden('request',$_SESSION['issue_request']);
            echo '<label>วิธีลงทะเบียน <select name="registration" id="mode"><option value="walkin">รับคิวทั่วไป</option><option value="existing">ผู้รับบริการเดิม (HN จำลอง)</option><option value="new">ผู้รับบริการใหม่ (รหัสจำลอง)</option>';
            if ($bridge) echo '<option value="card">ทดสอบเครื่องอ่านบัตร</option>';
            echo '</select></label><label id="demo-ref" hidden>HN จำลอง <select name="reference"><option>DEMO001</option><option>DEMO002</option><option>DEMO003</option></select></label>';
            if ($bridge) echo '<div id="bridge" hidden data-challenge="'.h(json_encode($bridge,JSON_THROW_ON_ERROR)).'"><button id="read-card" type="button">ตรวจพบบัตรทดสอบ</button><p id="card-result" role="status"></p></div>';
            hidden('proof','');
            echo '<p>เลือกประเภทบริการเพื่อออกบัตรคิว</p><div class="grid">';
            foreach($services as $service) echo '<button class="service" name="service" value="'.h($service['id']).'">'.h($service['name'])
                .'<small>'.((int)$service['waiting'] ? 'รออยู่ '.h($service['waiting']).' คิว' : 'ไม่มีคิวรอ').'</small></button>';
            if (!$services) echo '<p>ยังไม่มีบริการที่เปิดรับคิว กรุณาติดต่อเจ้าหน้าที่</p>';
            echo '</div></form>';
        });
    }
} catch (Throwable $error) {
    http_response_code($error instanceof Problem ? $error->status : ($p==='health' ? 503 : 500));
    $message=$error instanceof Problem ? $error->getMessage() : 'ระบบขัดข้อง กรุณาแจ้งเจ้าหน้าที่';
    if (!$error instanceof Problem) error_log('SCHQ failure: '.get_class($error).' code '.$error->getCode());
    if (in_array($p,['health','events','status','pulse'],true)) jsonOut(['ok'=>false,'error'=>$message]);
    page('ดำเนินการไม่สำเร็จ',function () use ($message,$p) {
        echo '<p>'.h($message).'</p><a href="'.($p==='staff' ? '?p=staff' : './').'">กลับไปลองใหม่</a>';
    });
}
