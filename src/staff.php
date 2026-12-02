<?php
declare(strict_types=1);
function staffPage(): void {
    if (empty($_SESSION['uid'])) {
        page('เข้าสู่ระบบเจ้าหน้าที่',function () {
            form('login');
            echo '<label>ชื่อบัญชี <input name="username" autocomplete="username" maxlength="64" required></label><label>รหัสผ่าน <input name="password" type="password" autocomplete="current-password" required></label>';
            button('เข้าสู่ระบบ');
        });
        return;
    }
    $user=authed(['admin','staff','triage']);
    page(match($user['role']) {'admin'=>'จัดการและรายงาน','triage'=>'คัดกรองโดยเจ้าหน้าที่',default=>'ช่องให้บริการ'},function () use ($user) {
        echo '<div class="bar"><strong>'.h($user['username']).'</strong><a href="?p=staff">โหลดข้อมูลล่าสุด</a>';
        if ($user['role']!=='admin') echo '<span id="pulse" data-sig="'.h(sql('SELECT COALESCE(MAX(id),0) FROM audit')->fetchColumn()).'">อัปเดตอัตโนมัติ</span><p id="pulse-notice" class="notice" hidden>มีความเปลี่ยนแปลงของคิว กด <a href="?p=staff">โหลดข้อมูลล่าสุด</a> เมื่อกรอกข้อมูลเสร็จ</p>';
        form('logout');
        button('ออกจากระบบ');
        echo '</div>';
        $services=sql('SELECT * FROM services ORDER BY code')->fetchAll();
        $enabled=array_values(array_filter($services,fn($row)=>$row['enabled']));
        if ($user['role']==='admin') {
            require __DIR__.'/admin.php';
            adminPage($services);
            return;
        }
        $columns=['label'=>'คิว','name'=>'ประเภทบริการ','state'=>'สถานะ','priority'=>'ระดับ','registration'=>'วิธีลงทะเบียน','demo_ref'=>'รหัสจำลอง'];
        if ($user['role']==='triage') {
            echo '<p class="urgent">กรณีฉุกเฉิน รับผู้ป่วยและแจ้งทีมทันทีตามแผนหน่วยงาน แล้วจึงบันทึกการออกจากคิว</p>';
            $rows=sql("SELECT t.*,s.code,s.name FROM tickets t JOIN services s ON s.id=t.service_id
                WHERE t.state IN ('waiting','held','called','serving')
                ORDER BY (t.day=CURRENT_DATE OR t.active_counter IS NOT NULL) DESC,priority DESC,queued_at,id LIMIT 250")->fetchAll();
            foreach($rows as $row) {
                echo '<article>';
                ticketSummary($row);
                if (in_array($row['state'],['waiting','held'],true)) {
                    form('priority'); hidden('id',$row['id']);
                    echo '<label>ระดับที่เจ้าหน้าที่กำหนด <select name="value"><option value="0">ปกติ</option><option value="1">เร่งด่วน</option><option value="2">เร่งด่วนสูง</option></select></label>';
                    button('บันทึกระดับ');
                }
                if ($row['day'] < date('Y-m-d') && in_array($row['state'],['waiting','held'],true)) {
                    form('closeStale'); hidden('id',$row['id']);
                    button('ปิดคิวค้างจาก '.$row['day']);
                }
                form('emergency'); hidden('id',$row['id']);
                echo '<label><input type="checkbox" name="value" value="1" required> ทีมรับช่วงฉุกเฉินแล้ว</label>';
                button('บันทึกการออกจากคิวฉุกเฉิน');
                echo '</article>';
            }
            if (!$rows) echo '<p>ไม่มีคิวสำหรับคัดกรอง</p>';
            return;
        }
        $counters=sql('SELECT c.* FROM user_counters u JOIN counters c ON c.id=u.counter_id
            WHERE u.user_id=? AND c.enabled=1 ORDER BY c.id',[$user['id']])->fetchAll();
        if (!$counters) echo '<p>บัญชีนี้ยังไม่มีช่องบริการที่เปิดอยู่</p>';
        foreach($counters as $counter) {
            echo '<section><h2>'.h($counter['name']).'</h2>';
            $eligible=sql('SELECT s.id,s.name FROM services s JOIN counter_services cs ON cs.service_id=s.id
                WHERE cs.counter_id=? AND s.enabled=1 ORDER BY s.code',[$counter['id']])->fetchAll();
            $tickets=sql("SELECT t.*,s.name,s.code FROM tickets t JOIN services s ON s.id=t.service_id
                WHERE t.counter_id=? AND t.state IN ('called','serving','held') ORDER BY t.id",[$counter['id']])->fetchAll();
            if ($eligible && !array_filter($tickets,fn($row)=>$row['active_counter']!==null)) {
                form('call'); hidden('counter',$counter['id']);
                echo '<label>ประเภทบริการ <select name="service"><option value="0">ทุกประเภทที่ช่องนี้รองรับ</option>';
                options($eligible);
                echo '</select></label>';
                button('เรียกคิวถัดไป');
            }
            $waiting=sql("SELECT CONCAT(s.code,LPAD(t.number,GREATEST(3,LENGTH(t.number)),'0')) label,s.name,t.priority,
                DATE_FORMAT(t.queued_at,'%H:%i') queued_at,TIMESTAMPDIFF(MINUTE,t.queued_at,NOW()) waited FROM tickets t JOIN services s ON s.id=t.service_id AND s.enabled=1
                JOIN counter_services cs ON cs.service_id=s.id WHERE cs.counter_id=?
                AND t.day=CURRENT_DATE AND t.state='waiting' ORDER BY t.priority DESC,t.queued_at,t.id LIMIT 50",[$counter['id']])->fetchAll();
            $count=(int)sql("SELECT COUNT(*) FROM tickets t JOIN services s ON s.id=t.service_id AND s.enabled=1
                JOIN counter_services cs ON cs.service_id=s.id WHERE cs.counter_id=? AND t.day=CURRENT_DATE AND t.state='waiting'",[$counter['id']])->fetchColumn();
            echo '<p class="count">คิวรอสำหรับช่องนี้ <strong>'.$count.'</strong> คิว'.($count>count($waiting) ? ' (แสดง '.count($waiting).' คิวแรก)' : '').'</p>';
            foreach($waiting as &$item) { $item['priority']=priorityName($item['priority']); $item['waited'].=' นาที'; }
            unset($item);
            if ($waiting) table($waiting,array_intersect_key($columns,array_flip(['label','name','priority']))+['queued_at'=>'เข้าคิวเวลา','waited'=>'รอแล้ว']);
            foreach($tickets as $row) {
                echo '<article>';
                ticketSummary($row);
                $actions=match($row['state']) {
                    'called'=>['recall'=>'เรียกซ้ำ','start'=>'เริ่มบริการ','hold'=>'พักคิว'],
                    'serving'=>['done'=>'เสร็จสิ้น','hold'=>'พักคิว'],
                    default=>['return'=>'คืนเข้าคิว']
                };
                echo '<div class="bar">';
                foreach($actions as $action=>$caption) { form($action); hidden('id',$row['id']); button($caption); }
                echo '</div>';
                $destinations=array_filter($enabled,fn($service)=>$service['id']!=$row['service_id']);
                if ($destinations) {
                    form('transfer'); hidden('id',$row['id']);
                    echo '<label>แผนกปลายทาง <select name="value">';
                    options($destinations);
                    echo '</select></label>'; button('ส่งต่อ');
                }
                echo '</article>';
            }
            echo '</section>';
        }
    });
}
function ticketSummary(array $row): void {
    echo '<h3>'.h(numberLabel($row)).' · '.h($row['name']).'</h3><p>'.h(statusName($row['state'])).' · '.h(priorityName($row['priority']));
    if ($row['day']!==date('Y-m-d')) echo ' · ค้างจากวันที่ '.h($row['day']);
    if ($row['demo_ref']) echo ' · '.h($row['demo_ref']);
    echo '</p>';
}
