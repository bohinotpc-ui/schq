<?php
declare(strict_types=1);
require_once __DIR__.'/bootstrap.php';

function numberLabel(array $ticket): string {
    return $ticket['code'] . str_pad((string)$ticket['number'],3,'0',STR_PAD_LEFT);
}
function createTicket(int $service, string $registration, ?string $reference, ?int $previous = null, int $priority = 0): array {
    $code = sql('SELECT s.code FROM services s WHERE s.id=? AND s.enabled=1 AND EXISTS (SELECT 1 FROM counter_services m JOIN counters c ON c.id=m.counter_id AND c.enabled=1 WHERE m.service_id=s.id)',[$service])->fetchColumn();
    if (!$code) throw new Problem('ประเภทบริการยังไม่มีช่องที่เปิดให้บริการ');
    $day = date('Y-m-d');
    sql('INSERT INTO sequences VALUES (?,?,1) ON DUPLICATE KEY UPDATE n=n+1',[$day,$service]);
    $number = (int)sql('SELECT n FROM sequences WHERE day=? AND service_id=?',[$day,$service])->fetchColumn();
    $token = bin2hex(random_bytes(32));
    sql('INSERT INTO tickets(day,service_id,number,registration,demo_ref,token_hash,expires_at,predecessor,priority)
         VALUES (?,?,?,?,?,?,DATE_ADD(NOW(),INTERVAL 24 HOUR),?,?)',
        [$day,$service,$number,$registration,$reference,hash('sha256',$token,true),$previous,$priority]);
    return ['id'=>(int)db()->lastInsertId(),'label'=>numberLabel(['code'=>$code,'number'=>$number]),'token'=>$token];
}
function assigned(int $user, int $counter): bool {
    return (bool)sql('SELECT 1 FROM user_counters uc JOIN counters c ON c.id=uc.counter_id WHERE user_id=? AND counter_id=? AND c.enabled=1',
        [$user,$counter])->fetchColumn();
}
function callNext(int $user, int $counter, int $service): array {
    return transaction(function () use ($user,$counter,$service) {
        if (!assigned($user,$counter)) throw new Problem('ไม่มีสิทธิ์ใช้ช่องนี้',403);
        if (sql('SELECT 1 FROM tickets WHERE active_counter=?',[$counter])->fetchColumn())
            throw new Problem('ช่องนี้กำลังให้บริการ',409);
        $ticket = sql("SELECT t.* FROM tickets t JOIN services s ON s.id=t.service_id AND s.enabled=1
            JOIN counter_services cs ON cs.service_id=t.service_id AND cs.counter_id=?
            WHERE t.day=CURRENT_DATE AND t.state='waiting' AND (?=0 OR t.service_id=?)
            ORDER BY priority DESC,queued_at,id LIMIT 1 FOR UPDATE",[$counter,$service,$service])->fetch();
        if (!$ticket) throw new Problem('ไม่มีคิวที่รออยู่',409);
        sql("UPDATE tickets SET state='called',counter_id=? WHERE id=?",[$counter,$ticket['id']]);
        sql('INSERT INTO announcements(ticket_id,counter_id) VALUES (?,?)',[$ticket['id'],$counter]);
        audit($user,'call',(int)$ticket['id'],['counter'=>$counter]);
        return ['id'=>(int)$ticket['id']];
    });
}
function moveTicket(int $user, string $role, int $id, string $action, int $value): array {
    return transaction(function () use ($user,$role,$id,$action,$value) {
        $ticket = sql('SELECT * FROM tickets WHERE id=? FOR UPDATE',[$id])->fetch();
        if (!$ticket) throw new Problem('ไม่พบคิว',404);
        $state = $ticket['state'];
        if ($action === 'closeStale') {
            if ($role !== 'triage') throw new Problem('เจ้าหน้าที่คัดกรองเท่านั้น',403);
            if ($ticket['day'] >= date('Y-m-d') || !in_array($state,['waiting','held'],true))
                throw new Problem('ปิดได้เฉพาะคิวรอหรือพักจากวันก่อน',409);
            sql("UPDATE tickets SET state='cancelled',counter_id=NULL,finished_at=NOW(6) WHERE id=?",[$id]);
            audit($user,$action,$id,['from'=>$state]);
            return [];
        }
        $counter = (int)$ticket['counter_id'];
        if ($action === 'priority' || $action === 'emergency') {
            if ($role !== 'triage') throw new Problem('เจ้าหน้าที่คัดกรองเท่านั้น',403);
            if (!in_array($state,['waiting','held','called','serving'],true)) throw new Problem('คิวปิดแล้ว',409);
            if ($action === 'emergency' && $value !== 1) throw new Problem('ยืนยันว่าทีมรับช่วงแล้ว');
            if ($action === 'priority') {
                if (!in_array($state,['waiting','held'],true) || !in_array($value,[0,1,2],true))
                    throw new Problem('กำหนดระดับได้สำหรับคิวรอหรือพักเท่านั้น',409);
                sql('UPDATE tickets SET priority=? WHERE id=?',[$value,$id]);
            } else {
                sql("UPDATE tickets SET state='emergency',counter_id=NULL,finished_at=NOW(6) WHERE id=?",[$id]);
            }
            audit($user,$action,$id,['level'=>$action==='priority' ? $value : null,'from'=>$state]);
            return [];
        }
        if ($role !== 'staff' || !$counter || !assigned($user,$counter)) throw new Problem('ไม่มีสิทธิ์จัดการคิวนี้',403);
        $allowed = [
            'recall'=>['called'], 'start'=>['called'], 'done'=>['serving'], 'hold'=>['called','serving'],
            'return'=>['held'], 'transfer'=>['called','serving','held']
        ];
        if (!in_array($state,$allowed[$action] ?? [],true)) throw new Problem('สถานะคิวไม่รองรับคำสั่งนี้',409);
        $result = [];
        switch ($action) {
            case 'recall':
                sql('INSERT INTO announcements(ticket_id,counter_id) VALUES (?,?)',[$id,$counter]);
                break;
            case 'start':
                sql("UPDATE tickets SET state='serving',started_at=NOW(6) WHERE id=?",[$id]);
                break;
            case 'done':
                sql("UPDATE tickets SET state='done',finished_at=NOW(6) WHERE id=?",[$id]);
                break;
            case 'hold':
                sql("UPDATE tickets SET state='held',started_at=NULL WHERE id=?",[$id]);
                break;
            case 'return':
                sql("UPDATE tickets SET state='waiting',counter_id=NULL,queued_at=NOW(6) WHERE id=?",[$id]);
                break;
            case 'transfer':
                if ($value === (int)$ticket['service_id']) throw new Problem('กรุณาเลือกแผนกอื่น');
                $new = createTicket($value,$ticket['registration'],$ticket['demo_ref'],$id,(int)$ticket['priority']);
                sql("UPDATE tickets SET state='transferred',finished_at=NOW(6) WHERE id=?",[$id]);
                $result = ['label'=>$new['label']];
                break;
        }
        audit($user,$action,$id,['counter'=>$counter,'from'=>$state,'destination'=>$result['label'] ?? null]);
        return $result;
    });
}
function ticketByToken(string $token): array {
    if (!preg_match('/^[a-f0-9]{64}$/D',$token)) throw new Problem('ไม่พบคิวหรือลิงก์หมดอายุ',404);
    $ticket = sql('SELECT * FROM tickets WHERE token_hash=? AND expires_at>NOW()',[hash('sha256',$token,true)])->fetch();
    if (!$ticket) throw new Problem('ไม่พบคิวหรือลิงก์หมดอายุ',404);
    while ($ticket['state']==='transferred') {
        $next = sql('SELECT * FROM tickets WHERE predecessor=?',[$ticket['id']])->fetch();
        if (!$next) break;
        $ticket = $next;
    }
    return $ticket;
}
function estimate(array $ticket, int $default): array {
    if ($ticket['state'] !== 'waiting') return ['ahead'=>null,'eta'=>null];
    $ahead = (int)sql("SELECT COUNT(*) FROM tickets WHERE day=? AND service_id=? AND state='waiting'
        AND (priority>? OR (priority=? AND (queued_at<? OR (queued_at=? AND id<?))))",
        [$ticket['day'],$ticket['service_id'],$ticket['priority'],$ticket['priority'],$ticket['queued_at'],$ticket['queued_at'],$ticket['id']])->fetchColumn();
    $capacity = sql('SELECT COUNT(*) total,COUNT(t.id) busy FROM counter_services cs JOIN counters c ON c.id=cs.counter_id
        LEFT JOIN tickets t ON t.active_counter=c.id WHERE cs.service_id=? AND c.enabled=1',[$ticket['service_id']])->fetch();
    $average = (float)sql("SELECT AVG(duration) FROM (SELECT TIMESTAMPDIFF(SECOND,started_at,finished_at) duration
        FROM tickets WHERE service_id=? AND state='done' AND started_at IS NOT NULL ORDER BY finished_at DESC LIMIT 20) samples",[$ticket['service_id']])->fetchColumn();
    $minutes = $average > 0 ? max(1,$average/60) : $default;
    $total = (int)$capacity['total'];
    return ['ahead'=>$ahead,'eta'=>$total && $ticket['day']===date('Y-m-d') ? (int)ceil(floor(($ahead+(int)$capacity['busy'])/$total)*$minutes) : null];
}
