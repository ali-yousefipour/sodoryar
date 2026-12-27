<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require dirname(__DIR__) . '/src/bootstrap.php';
if ($argc !== 3) { fwrite(STDERR,"Usage: php scripts/create-admin.php <username> <full-name>\nPassword will be read from stdin.\n"); exit(1); }
$username = $argv[1]; $name = $argv[2];
if (!preg_match('/^[a-zA-Z0-9_.-]{3,100}$/',$username)) { fwrite(STDERR,"Invalid username\n"); exit(1); }
fwrite(STDOUT,"Password (15-128 characters): ");
$password = rtrim((string)fgets(STDIN),"\r\n");
auth_require_version_schema();
$hash=auth_password_hash($password);
query('INSERT INTO users(company_id,username,password_hash,full_name,role) VALUES(NULL,?,?,?,?)',[$username,$hash,$name,'superadmin']);
fwrite(STDOUT,"Superadmin created. Remove this script from public deployment.\n");

