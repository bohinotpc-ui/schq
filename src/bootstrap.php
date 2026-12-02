<?php
declare(strict_types=1);
date_default_timezone_set('Asia/Bangkok');
function env(string $key, string $default = ''): string {
    $value = getenv($key);
    return $value === false ? $default : $value;
}
function db(): PDO {
    static $db;
    if (!$db) {
        $db = new PDO(env('DB_DSN','mysql:host=127.0.0.1;dbname=schq;charset=utf8mb4'), env('DB_USER','schq'), env('DB_PASSWORD'), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false
        ]);
        $db->exec("SET time_zone = '+07:00'");
    }
    return $db;
}
function sql(string $query, array $params = []): PDOStatement {
    $statement = db()->prepare($query);
    $statement->execute($params);
    return $statement;
}
final class Problem extends RuntimeException {
    public function __construct(string $message, public int $status = 400) { parent::__construct($message); }
}
function transaction(callable $operation): mixed {
    db()->beginTransaction();
    try {
        sql('SELECT id FROM queue_mutex WHERE id=1 FOR UPDATE')->fetch();
        $result = $operation();
        db()->commit();
        return $result;
    } catch (Throwable $error) {
        if (db()->inTransaction()) db()->rollBack();
        throw $error;
    }
}
function audit(?int $actor, string $action, ?int $ticket, array $detail = []): void {
    sql('INSERT INTO audit(actor,action,ticket_id,detail) VALUES(?,?,?,?)',
        [$actor,$action,$ticket,json_encode($detail, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
}
function throttle(string $scope, int $limit): void {
    $bucket = intdiv(time(),60);
    $key = hash('sha256', $scope . '|' . ($_SERVER['REMOTE_ADDR'] ?? 'cli'), true);
    if (random_int(1,50)===1) sql('DELETE FROM login_limits WHERE time_bucket<?',[$bucket-60]);
    sql('INSERT INTO login_limits VALUES (?,?,1) ON DUPLICATE KEY UPDATE attempts=attempts+1',[$key,$bucket]);
    if ((int)sql('SELECT attempts FROM login_limits WHERE key_hash=? AND time_bucket=?',[$key,$bucket])->fetchColumn() > $limit)
        throw new Problem('กรุณารอสักครู่แล้วลองใหม่',429);
}
function priorityName(int|string $level): string {
    return [0=>'ปกติ',1=>'เร่งด่วน',2=>'เร่งด่วนสูง'][(int)$level] ?? (string)$level;
}
function thaiDateTime(string $value): string {
    $time=strtotime($value);
    return date('j/n/',$time).((int)date('Y',$time)+543).date(' H:i',$time).' น.';
}
