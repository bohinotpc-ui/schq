<?php
declare(strict_types=1);
require __DIR__.'/../src/bootstrap.php';
if (PHP_SAPI!=='cli') exit(1);
[$program,$action,$username,$role]=array_pad($argv,4,'');
if (!preg_match('/^[a-zA-Z0-9_.-]{3,64}$/D',$username) || !in_array($action,['set','disable'],true)) {
    fwrite(STDERR,"Usage: php bin/user.php set USER admin|staff|triage (password on stdin)\n       php bin/user.php disable USER\n");
    exit(2);
}
if ($action==='disable') {
    sql('UPDATE users SET enabled=0 WHERE username=?',[$username]);
    exit;
}
if (!in_array($role,['admin','staff','triage'],true)) exit(2);
$password=rtrim((string)fgets(STDIN),"\r\n");
if (strlen($password)<14 || strlen($password)>72) {
    fwrite(STDERR,"Password must contain 14–72 bytes.\n");
    exit(2);
}
$hash=password_hash($password,PASSWORD_DEFAULT);
sql('INSERT INTO users(username,password_hash,role) VALUES(?,?,?) ON DUPLICATE KEY UPDATE password_hash=?,role=?,enabled=1',
    [$username,$hash,$role,$hash,$role]);
