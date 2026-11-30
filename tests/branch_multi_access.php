<?php
declare(strict_types=1);
/** Standalone branch authorization regression: one operator may work in both assigned branches. */
function user(): array { return ['id'=>42,'role'=>'operator']; }
function tenant_id(): int { return 9; }
function db(): object {
    static $db=null;
    return $db??=new class { public function inTransaction(): bool { return false; } };
}
function query(string $sql,array $parameters=[]): object {
    if (!str_contains($sql,'user_branch_assignments')) {
        throw new RuntimeException('Unexpected query in branch contract test.');
    }
    if($parameters!==[9,42])throw new RuntimeException('Incorrect tenant/actor scope.');
    return new class {
        public function fetchAll(): array {
            return [
                ['id'=>101,'name'=>'شعبه اول','branch_number'=>1,'is_default'=>1],
                ['id'=>202,'name'=>'شعبه دوم','branch_number'=>2,'is_default'=>0]
            ];
        }
    };
}
require dirname(__DIR__).'/src/branches.php';
if(branch_require(9,42,101)!==101 || branch_require(9,42,202)!==202) {
    throw new RuntimeException('Both explicitly granted branches must allow invoice creation.');
}
try {
    branch_require(9,42,303);
    throw new RuntimeException('Unassigned branch must be rejected.');
} catch(RuntimeException $ex) {
    if(!str_contains($ex->getMessage(),'مجاز نیست'))throw $ex;
}
echo "Multi-branch authorization contract passed.\n";
