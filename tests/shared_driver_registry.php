<?php
declare(strict_types=1);
/** Offline contract: the shared driver registry can attach the same driver to multiple companies. */
$attached=[];
$lastTenant=0;
function ascii_digits(string $value): string {
    return str_replace(['۰','۱','۲','۳','۴','۵','۶','۷','۸','۹','٠','١','٢','٣','٤','٥','٦','٧','٨','٩'],str_split('01234567890123456789'),$value);
}
function query(string $sql,array $args=[]): object {
    global $attached,$lastTenant;
    if(str_starts_with($sql,'SELECT national_code,first_name,last_name,mobile,line_area,line_code FROM global_drivers')) {
        return new class {
            public function fetch(): array {
                return ['national_code'=>'0012345678','first_name'=>'محمد','last_name'=>'آزمایشی','mobile'=>'09123456789','line_area'=>'خط اول','line_code'=>'1'];
            }
        };
    }
    if(str_starts_with($sql,'INSERT INTO customers(')){
        $lastTenant=(int)$args[0];
        $attached[$lastTenant]=$args[1];
        return new class {};
    }
    throw new RuntimeException('Unexpected SQL in shared driver test.');
}
function db(): object {
    return new class {
        public function lastInsertId(): string {
            global $lastTenant;
            return (string)($lastTenant*100+1);
        }
    };
}
require dirname(__DIR__).'/src/modules.php';
$a=attach_global_driver(5,'۰۰۱۲۳۴۵۶۷۸');
$b=attach_global_driver(8,'0012345678');
if($a!==501 || $b!==801 || $attached!==[5=>'0012345678',8=>'0012345678']) {
    throw new RuntimeException('Shared driver must be usable independently in both companies.');
}
echo "Cross-company shared driver lookup and attachment contract passed.\n";
