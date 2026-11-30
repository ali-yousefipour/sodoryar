<?php
declare(strict_types=1);

/**
 * Standalone, offline contract tests for void/refund separation and POS reuse.
 * Database queries are simulated; real MariaDB integration remains a separate gate.
 */
$queries=[];
$events=[];
$duplicateActive=false;
function db(): object {
    static $db=null;
    return $db??=new class {
        public function inTransaction(): bool { return true; }
    };
}
function database_table_exists(string $table): bool { return in_array($table,['invoice_voids','invoice_payments'],true); }
function invoice_checked_total(mixed $amount): int { return (int)$amount; }
function audit(string $event, string $details, ?int $tenant=null): void {
    global $events;
    $events[]=$event;
}
function query(string $sql,array $args=[]): object {
    global $queries,$duplicateActive;
    $queries[]=$sql;
    if (str_contains($sql,'information_schema.TABLES')) {
        return new class {
            public function fetchColumn(): int { return 1; }
        };
    }
    if(str_contains($sql,'FROM invoice_payments WHERE company_id=? AND invoice_id=?')) {
        return new class {
            public function fetchAll(): array {
                return [['id'=>7,'amount'=>50000,'payment_method'=>'pos','tracking_number'=>'ABC123','terminal_id'=>3]];
            }
        };
    }
    if(str_contains($sql,'FROM invoice_void_refunds WHERE company_id=? AND invoice_id=?')) {
        return new class {
            public function fetchAll(): array { return []; }
        };
    }
    if(str_contains($sql,'FROM invoice_payments p WHERE p.company_id=')) {
        return new class {
            public function fetch(): array|false {
                global $duplicateActive;
                return $duplicateActive?['id'=>31]:false;
            }
        };
    }
    return new class {
        public function fetch(): array { return ['id'=>1]; }
    };
}
require dirname(__DIR__).'/src/invoice_payments.php';
function expect(bool $ok,string $message): void {
    if(!$ok)throw new RuntimeException($message);
}
invoice_refund_for_void(1,19,[]);
expect(in_array('invoice.void.without_refund',$events,true),'Void without refund must not require references.');
expect(!in_array('invoice.refund.confirmed',$events,true),'Void without refund must not post money movements.');

try {
    invoice_refund_for_void(1,19,['refund_confirmed'=>'1']);
    throw new RuntimeException('Missing refund references should be rejected.');
} catch(RuntimeException $ex) {
    expect(str_contains($ex->getMessage(),'مرجع استرداد'),'Wrong validation for confirmed refunds.');
}
$row=['method'=>'pos','tracking'=>'ABC123','terminal'=>3];
assert_unique_invoice_pos_receipt(1,$row,'2026-11-30 12:00:00');
$duplicateSql=implode("\n",$queries);
expect(str_contains($duplicateSql,'NOT EXISTS (SELECT 1 FROM invoice_voids'),
    'Voided invoices must not block reuse of POS references.');
$duplicateActive=true;
try {
    assert_unique_invoice_pos_receipt(1,$row,'2026-11-30 12:00:00');
    throw new RuntimeException('Duplicate active POS payment should be rejected.');
} catch(RuntimeException $ex) {
    expect(str_contains($ex->getMessage(),'تکراری'),'Active duplicate was not detected.');
}
echo "Invoice void/refund and POS reuse offline contract tests passed.\n";
