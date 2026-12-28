<?php
declare(strict_types=1);
/** Disposable MariaDB fixture for browser E2E: never execute on production. */
if (getenv('SODORYAR_INTEGRATION')!=='1'
    || getenv('DB_NAME')!=='sodoryar_integration_test'
    || !in_array(getenv('DB_HOST'),['127.0.0.1','localhost'],true)) {
    fwrite(STDERR,"Refusing to seed financial E2E outside isolated CI database.\n");
    exit(2);
}
require dirname(__DIR__).'/src/bootstrap.php';

$hash=password_hash('Temporary-Test-Passphrase-123!',PASSWORD_DEFAULT);
query("INSERT INTO users(company_id,username,password_hash,full_name,role) VALUES(NULL,'ci_sms_super',?,'CI SMS Super','superadmin')",[$hash]);
foreach (['ci-tenant-a'=>'a','ci-tenant-b'=>'b'] as $slug=>$suffix) {
    $tenant=(int)query('SELECT id FROM companies WHERE slug=?',[$slug])->fetchColumn();
    if ($tenant<1) throw new RuntimeException('Missing disposable company fixture: '.$slug);
    if($suffix==='b')query("INSERT INTO app_settings(company_id,setting_key,setting_value) VALUES(?,'sms_registry_scope',?)",[$tenant,'global:'.str_repeat('a',32)]);
    query('INSERT INTO users(company_id,username,password_hash,full_name,role) VALUES(?,?,?,?,?)',
        [$tenant,'ci_manager_'.$suffix,$hash,'CI E2E Manager '.strtoupper($suffix),'company_admin']);
    $manager=(int)db()->lastInsertId();
    $branch=(int)query('SELECT id FROM branches WHERE company_id=? AND branch_number=1',[$tenant])->fetchColumn();
    if(!$branch)throw new RuntimeException('Missing migrated central branch for browser fixture');
    query('INSERT INTO user_branch_assignments(company_id,user_id,branch_id,is_default,is_active) VALUES(?,?,?,1,1)',[$tenant,$manager,$branch]);
    query('INSERT INTO cash_registers(company_id,branch_id,name) VALUES(?,?,?)',[$tenant,$branch,'CI E2E register '.$suffix]);
    $register=(int)db()->lastInsertId();
    query("INSERT INTO cash_shifts(company_id,register_id,operator_id,opening_cash,started_at,status) VALUES(?,?,?,0,NOW(),'open')",[$tenant,$register,$manager]);
    query('INSERT INTO pos_settings(company_id,brand,is_active) VALUES(?,?,1)',[$tenant,'CI E2E Terminal']);
    $terminal=(int)db()->lastInsertId();
    query('INSERT INTO pos_branch_assignments(company_id,terminal_id,branch_id,effective_from) VALUES(?,?,?,NOW())',[$tenant,$terminal,$branch]);
    $serviceTitle='CI E2E Service '.strtoupper($suffix);
    $servicePrice=$suffix==='a'?45000:99999;
    query('INSERT INTO services(company_id,branch_id,title,price,is_active) VALUES(?,?,?,?,1)',
        [$tenant,$branch,$serviceTitle,$servicePrice]);
    $serviceId=(int)db()->lastInsertId();
    query('UPDATE services SET catalog_key=? WHERE id=? AND company_id=?',[$serviceId,$serviceId,$tenant]);
    query("INSERT INTO service_rate_versions(company_id,service_id,effective_from,service_title,rate,changed_by,reason) VALUES(?,?,'1000-01-01',?,?,?,'تعرفه اولیه آزمون مرورگر')",
        [$tenant,$serviceId,$serviceTitle,$servicePrice,$manager]);
}
query('INSERT INTO global_drivers(national_code,first_name,last_name,mobile,line_area) VALUES(?,?,?,?,?) ON DUPLICATE KEY UPDATE national_code=VALUES(national_code)',
    ['1234567890','CI','Driver','09123456789','خط آزمایشی']);
query('INSERT INTO global_drivers(national_code,first_name,last_name,mobile,line_area) VALUES(?,?,?,?,?)', ['0098765493','CI','Registry only','09123456781','خط سراسری فقط']);
echo "Disposable E2E tenants, managers, services and driver seeded.\n";

foreach(['ci_operator_a','ci_operator_b'] as $username){
    $uid=(int)query('SELECT id FROM users WHERE username=?',[$username])->fetchColumn();
    foreach(['expenses.view','expenses.create'] as $permission)query('INSERT IGNORE INTO user_permissions(user_id,permission_key) VALUES(?,?)',[$uid,$permission]);
}
$permissionTenant=(int)query("SELECT id FROM companies WHERE slug='ci-tenant-a'")->fetchColumn();
$permissionBranch=(int)query('SELECT id FROM branches WHERE company_id=? AND branch_number=1',[$permissionTenant])->fetchColumn();
foreach(['ci_expense_viewer','ci_expense_none'] as $name){
    query('INSERT INTO users(company_id,username,password_hash,full_name,role) VALUES(?,?,?,?,?)',[$permissionTenant,$name,$hash,$name,'operator']);
    $id=(int)db()->lastInsertId();
    query('INSERT INTO user_branch_assignments(company_id,user_id,branch_id,is_default,is_active) VALUES(?,?,?,1,1)',[$permissionTenant,$id,$permissionBranch]);
    if($name==='ci_expense_viewer')query('INSERT INTO user_permissions(user_id,permission_key) VALUES(?,?)',[$id,'expenses.view']);
}


foreach(['ci-tenant-a'=>'a','ci-tenant-b'=>'b'] as $slug=>$suffix){
    $company=(int)query('SELECT id FROM companies WHERE slug=?',[$slug])->fetchColumn();
    query('INSERT INTO users(company_id,username,password_hash,full_name,role) VALUES(?,?,?,?,?)',[$company,'ci_auth_web_'.$suffix,$hash,'CI Auth Web '.strtoupper($suffix),'company_admin']);
    $uid=(int)db()->lastInsertId();
    $branch=(int)query('SELECT id FROM branches WHERE company_id=? AND branch_number=1',[$company])->fetchColumn();
    query('INSERT INTO user_branch_assignments(company_id,user_id,branch_id,is_default,is_active) VALUES(?,?,?,1,1)',[$company,$uid,$branch]);
}

// Separate target with credentials different from the actor; only disposable CI.
$resetTenant=(int)query("SELECT id FROM companies WHERE slug='ci-tenant-b'")->fetchColumn();
query('INSERT INTO users(company_id,username,password_hash,full_name,role) VALUES(?,?,?,?,?)',[
    $resetTenant,'ci_auth_reset_target',password_hash('CI-Target-Original-Password-987!',PASSWORD_DEFAULT),'CI Reset Target','company_admin'
]);
