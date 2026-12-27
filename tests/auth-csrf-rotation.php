<?php
declare(strict_types=1);

require dirname(__DIR__).'/src/bootstrap.php';

$before=csrf_token();
if (!preg_match('/^[a-f0-9]{64}$/D',$before)) {
    throw new RuntimeException('Initial CSRF token is malformed.');
}
rotate_csrf_token();
$after=csrf_token();
if ($after===$before || !preg_match('/^[a-f0-9]{64}$/D',$after)) {
    throw new RuntimeException('CSRF token was not rotated after an identity change.');
}
if (!hash_equals($after,(string)$_SESSION['csrf'])) {
    throw new RuntimeException('Rotated token is not in PHP session.');
}
if (csrf_token()!==$after) {
    throw new RuntimeException('New CSRF token does not remain stable within a session.');
}
$controller=str_replace("\r\n","\n",(string)file_get_contents(__DIR__.'/../public/index.php'));
foreach ([
    'if(!session_regenerate_id(true))throw',
    "\$_SESSION['selected_company'] = (int)\$id; rotate_csrf_token();",
    "unset(\$_SESSION['selected_company']); rotate_csrf_token();",
] as $contract) {
    if (!str_contains($controller,$contract)) {
        throw new RuntimeException('Missing CSRF rotation at a privilege or tenant boundary.');
    }
}
$auth=(string)file_get_contents(__DIR__.'/../src/auth.php');
if(!preg_match('/function auth_session_rotate[\s\S]*?session_regenerate_id\(true\)[\s\S]*?rotate_csrf_token\(\)/',$auth))throw new RuntimeException('Credential rotation must regenerate session and CSRF.');
if(!preg_match('/session_regenerate_id\(true\)[^\n]*\n\s*rotate_csrf_token\(\)/',$controller))throw new RuntimeException('Web login must rotate session and CSRF.');
echo "Authentication and tenant transition CSRF rotation passed\n";

