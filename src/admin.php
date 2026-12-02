<?php
declare(strict_types=1);
function updateCatalog(int $actor): void {
    transaction(function () use ($actor) {
        $kind=(string)($_POST['kind'] ?? '');
        $id=integer('id');
        $name=trim((string)($_POST['name'] ?? ''));
        $enabled=isset($_POST['enabled']) ? 1 : 0;
        if ($kind==='service' || $kind==='counter') {
            if ($name==='' || mb_strlen($name)>100) throw new Problem('ชื่อยาวได้สูงสุด 100 ตัวอักษร');
            if ($kind==='service') {
                $code=(string)($_POST['code'] ?? '');
                $minutes=integer('minutes');
                if (!preg_match('/^[A-Z]$/D',$code) || $minutes<1 || $minutes>480)
                    throw new Problem('ใช้รหัส A–Z และเวลา 1–480 นาที');
                if ($id) {
                    if (!$enabled && sql("SELECT 1 FROM tickets WHERE service_id=? AND state IN ('waiting','called','serving','held') LIMIT 1",[$id])->fetchColumn())
                        throw new Problem('ยังมีคิวเปิดอยู่ในบริการนี้',409);
                    sql('UPDATE services SET name=?,minutes=?,enabled=? WHERE id=?',[$name,$minutes,$enabled,$id]);
                } else {
                    if (sql('SELECT 1 FROM services WHERE code=?',[$code])->fetchColumn()) throw new Problem('รหัสบริการนี้มีแล้ว',409);
                    sql('INSERT INTO services(code,name,minutes,enabled) VALUES(?,?,?,?)',[$code,$name,$minutes,$enabled]);
                }
            } else {
                if ($id) {
                    if (!$enabled && sql("SELECT 1 FROM tickets WHERE counter_id=? AND state IN ('called','serving','held') LIMIT 1",[$id])->fetchColumn())
                        throw new Problem('ยังมีคิวเปิดอยู่ที่ช่องนี้',409);
                    sql('UPDATE counters SET name=?,enabled=? WHERE id=?',[$name,$enabled,$id]);
                } else sql('INSERT INTO counters(name,enabled) VALUES(?,?)',[$name,$enabled]);
            }
            if (!$id) $id=(int)db()->lastInsertId();
        } elseif ($kind==='mapping' || $kind==='assignment') {
            $counter=integer('counter');
            $other=integer('target');
            if ($kind==='mapping') {
                if ($enabled) sql('INSERT INTO counter_services VALUES (?,?) ON DUPLICATE KEY UPDATE counter_id=counter_services.counter_id',[$counter,$other]);
                else sql('DELETE FROM counter_services WHERE counter_id=? AND service_id=?',[$counter,$other]);
            } else {
                if ($enabled) sql('INSERT INTO user_counters VALUES (?,?) ON DUPLICATE KEY UPDATE user_id=user_counters.user_id',[$other,$counter]);
                else {
                    if (sql("SELECT 1 FROM tickets WHERE counter_id=? AND state IN ('called','serving','held') LIMIT 1",[$counter])->fetchColumn())
                        throw new Problem('จัดการคิวที่เปิดอยู่ให้เสร็จก่อนถอนสิทธิ์',409);
                    sql('DELETE FROM user_counters WHERE user_id=? AND counter_id=?',[$other,$counter]);
                }
            }
            audit($actor,$kind,null,['counter'=>$counter,'target'=>$other,'enabled'=>$enabled]);
            return;
        } else throw new Problem('คำสั่งผู้ดูแลไม่ถูกต้อง');
        audit($actor,$kind,null,['id'=>$id,'enabled'=>$enabled]);
    });
}
const REPORT_COLUMNS=['name'=>'บริการ','issued'=>'ออกบัตร','done'=>'เสร็จสิ้น','open'=>'ยังเปิดอยู่','transferred'=>'ส่งต่อ',
    'emergency'=>'ฉุกเฉิน','cancelled'=>'ปิดคิวค้าง','wait_minutes'=>'รอเฉลี่ย (นาที)','service_minutes'=>'ให้บริการเฉลี่ย (นาที)',
    'ratings'=>'จำนวนประเมิน','score'=>'คะแนนเฉลี่ย'];
function reportDay(): string {
    $today=date('Y-m-d');
    $day=is_string($_GET['day'] ?? null) ? $_GET['day'] : $today;
    $parsed=DateTimeImmutable::createFromFormat('!Y-m-d',$day);
    return $parsed && $parsed->format('Y-m-d')===$day ? $day : $today;
}
function reportRows(string $day): array {
    $rows=sql("SELECT s.name,COUNT(*) issued,SUM(t.state='done') done,SUM(t.state IN ('waiting','called','serving','held')) open,
        SUM(t.state='transferred') transferred,SUM(t.state='emergency') emergency,SUM(t.state='cancelled') cancelled,
        ROUND(AVG(CASE WHEN t.started_at IS NOT NULL THEN TIMESTAMPDIFF(SECOND,t.created_at,t.started_at)/60 END),1) wait_minutes,
        ROUND(AVG(CASE WHEN t.state='done' THEN TIMESTAMPDIFF(SECOND,t.started_at,t.finished_at)/60 END),1) service_minutes,
        COUNT(r.score) ratings,ROUND(AVG(r.score),2) score
        FROM tickets t JOIN services s ON s.id=t.service_id LEFT JOIN ratings r ON r.ticket_id=t.id
        WHERE t.day=? GROUP BY s.id,s.code,s.name ORDER BY s.code",[$day])->fetchAll();
    if (!$rows) return [];
    $total=['name'=>'รวมทุกบริการ'];
    foreach (['issued','done','open','transferred','emergency','cancelled','ratings'] as $key) $total[$key]=array_sum(array_column($rows,$key));
    $overall=sql("SELECT ROUND(AVG(CASE WHEN t.started_at IS NOT NULL THEN TIMESTAMPDIFF(SECOND,t.created_at,t.started_at)/60 END),1) wait_minutes,
        ROUND(AVG(CASE WHEN t.state='done' THEN TIMESTAMPDIFF(SECOND,t.started_at,t.finished_at)/60 END),1) service_minutes,
        ROUND(AVG(r.score),2) score FROM tickets t LEFT JOIN ratings r ON r.ticket_id=t.id WHERE t.day=?",[$day])->fetch();
    $rows[]=$total+$overall;
    return $rows;
}
function reportCsv(string $day): never {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="schq-report-'.$day.'.csv"');
    $out=fopen('php://output','w');
    fwrite($out,"\xEF\xBB\xBF");
    fputcsv($out,['วันที่',...array_values(REPORT_COLUMNS)]);
    foreach (reportRows($day) as $row) {
        $line=[$day];
        foreach (array_keys(REPORT_COLUMNS) as $key) {
            $value=(string)($row[$key] ?? '');
            $line[]=preg_match('/^[=+\-@\t\r]/',$value) ? "'".$value : $value;
        }
        fputcsv($out,$line);
    }
    fclose($out);
    exit;
}
function adminPage(array $services): void {
    $counters=sql('SELECT * FROM counters ORDER BY id')->fetchAll();
    $users=sql("SELECT id,username FROM users WHERE role='staff' AND enabled=1 ORDER BY username")->fetchAll();
    $day=reportDay();
    echo '<section><h2>รายงานรายวัน</h2><form method="get"><input type="hidden" name="p" value="staff"><label>วันที่ออกคิว <input type="date" name="day" value="'.h($day).'"></label><button>ดูรายงาน</button> <a href="?p=report&amp;day='.h($day).'">ดาวน์โหลด CSV</a></form>';
    $rows=reportRows($day);
    if (!$rows) echo '<p>ไม่มีคิวในวันที่เลือก</p>';
    else table($rows,REPORT_COLUMNS);
    $hours=sql('SELECT HOUR(created_at) hour,COUNT(*) amount FROM tickets WHERE day=? AND predecessor IS NULL GROUP BY HOUR(created_at) ORDER BY hour',[$day])->fetchAll();
    if ($hours) {
        $max=max(array_column($hours,'amount'));
        echo '<h3>จำนวนผู้รับบัตรคิวรายชั่วโมง</h3><div class="scroll"><table><thead><tr><th>ช่วงเวลา</th><th>จำนวน</th><th>สัดส่วน</th></tr></thead><tbody>';
        foreach ($hours as $row) printf('<tr><td>%02d:00–%02d:59</td><td>%d</td><td><meter min="0" max="%d" value="%d"></meter></td></tr>',$row['hour'],$row['hour'],$row['amount'],$max,$row['amount']);
        echo '</tbody></table></div>';
    }
    echo '</section><section><h2>ประเภทบริการและช่องบริการ</h2>';
    foreach (['service'=>$services,'counter'=>$counters] as $kind=>$rows) {
        foreach (array_merge($rows,[['id'=>0,'name'=>'','code'=>'','minutes'=>10,'enabled'=>1]]) as $row) {
            form('catalog'); hidden('kind',$kind); hidden('id',$row['id']);
            echo '<label>ชื่อ'.($kind==='service'?'ประเภทบริการ':'ช่องบริการ').' <input name="name" required maxlength="100" value="'.h($row['name']).'"></label>';
            if ($kind==='service') echo '<label>รหัส <input name="code" maxlength="1" pattern="[A-Z]" required '.($row['id']?'readonly ':'').'value="'.h($row['code']).'"></label><label>นาที <input type="number" name="minutes" min="1" max="480" value="'.h($row['minutes']).'" required></label>';
            echo '<label><input type="checkbox" name="enabled" '.($row['enabled']?'checked':'').'> เปิดใช้งาน</label>';
            button($row['id']?'บันทึก':'เพิ่ม');
        }
    }
    echo '</section><section><h2>ช่องและสิทธิ์เจ้าหน้าที่</h2>';
    table(sql('SELECT c.name counter,s.name target FROM counter_services m JOIN counters c ON c.id=m.counter_id JOIN services s ON s.id=m.service_id ORDER BY c.id,s.id')->fetchAll(),['counter'=>'ช่อง','target'=>'บริการ']);
    table(sql('SELECT c.name counter,u.username target FROM user_counters m JOIN counters c ON c.id=m.counter_id JOIN users u ON u.id=m.user_id ORDER BY c.id,u.id')->fetchAll(),['counter'=>'ช่อง','target'=>'บัญชี']);
    foreach (['mapping'=>$services,'assignment'=>$users] as $kind=>$rows) {
        if (!$rows || !$counters) continue;
        form('catalog'); hidden('kind',$kind);
        echo '<label>ช่อง <select name="counter">'; options($counters);
        echo '</select></label><label>'.($kind==='mapping'?'บริการ':'บัญชี').' <select name="target">'; options($rows,'id',$kind==='mapping'?'name':'username');
        echo '</select></label><label><input type="checkbox" name="enabled" checked> มอบหมาย (เอาเครื่องหมายออกเพื่อถอน)</label>';
        button('บันทึกการมอบหมาย');
    }
    echo '</section><section><h2>ประวัติการทำรายการล่าสุด</h2>';
    table(sql('SELECT a.created_at,u.username,a.action,a.ticket_id,a.detail FROM audit a LEFT JOIN users u ON u.id=a.actor ORDER BY a.id DESC LIMIT 100')->fetchAll(),
        ['created_at'=>'เวลา','username'=>'บัญชี','action'=>'รายการ','ticket_id'=>'รหัสคิวภายใน','detail'=>'รายละเอียด']);
    echo '</section>';
}
