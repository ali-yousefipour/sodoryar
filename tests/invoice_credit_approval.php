<?php
declare(strict_types=1);
/** Offline policy test: an excess receipt never creates customer credit by itself. */
$approvals=[];$events=[];
function database_table_exists(string $table): bool {return $table==='invoice_credit_approvals';}
function user(): array {return ['id'=>41,'role'=>'company_admin'];}
function db(): object {
    static $db=null;
    return $db??=new class {
        public function inTransaction(): bool {return true;}
    };
}
function audit(string $action,string $payload,?int $tenant=null): void {
    global $events;$events[]=$action;
}
function query(string $sql,array $args=[]): object {
    global $approvals;
    if(str_contains($sql,'SELECT approved_amount FROM invoice_credit_approvals')){
        $value=$approvals[$args[0].':'.$args[1]]??false;
        return new class($value) {
            public function __construct(private mixed $value) {}
            public function fetchColumn(): mixed {return $this->value;}
        };
    }
    if(str_contains($sql,'INSERT INTO invoice_credit_approvals')){
        $approvals[$args[0].':'.$args[1]]=$args[2];
    }elseif(str_contains($sql,'DELETE FROM invoice_credit_approvals')){
        unset($approvals[$args[0].':'.$args[1]]);
    }else{
        throw new RuntimeException('Unexpected SQL: '.$sql);
    }
    return new class {};
}
require dirname(__DIR__).'/src/invoice_payments.php';
function ensure(bool $condition,string $message): void {
    if(!$condition)throw new RuntimeException($message);
}
ensure(invoice_approved_credit(7,11,150,100)===0,'Legacy excess was auto-credited.');
try{
    invoice_confirm_overpayment(7,11,100,150,[],'CI approval test');
    throw new RuntimeException('Unapproved excess was accepted.');
}catch(RuntimeException $ex){
    ensure(str_contains($ex->getMessage(),'تأیید'),'Wrong missing-approval validation.');
}
ensure($approvals===[],'Unapproved credit persisted.');
invoice_confirm_overpayment(7,11,100,150,['approve_customer_credit'=>'1'],'CI explicit approval');
ensure(invoice_approved_credit(7,11,150,100)===50,'Approved credit amount incorrect.');
ensure(invoice_approved_credit(7,11,130,100)===30,'Refund must reduce available credit.');
ensure(invoice_approved_credit(7,11,200,100)===50,'Historic approval must cap later excess.');
ensure(invoice_approved_credit(8,11,150,100)===0,'Approval leaked between companies.');
invoice_confirm_overpayment(7,11,100,100,[],'CI credit revocation');
ensure(invoice_approved_credit(7,11,150,100)===0,'Canceled approval reactivated.');
ensure(in_array('invoice.credit.approved',$events,true),'Approval audit is missing.');
ensure(str_contains(invoice_approved_credit_sql('i','COALESCE(pay.paid,0)'),'invoice_credit_approvals'),
    'Operational SQL ignores explicit approval ledger.');
echo "Explicit invoice credit approval and revocation tests passed.\n";
