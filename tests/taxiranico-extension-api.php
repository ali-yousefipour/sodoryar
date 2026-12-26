<?php
declare(strict_types=1);

/** Offline quote and input tests for the extension invoice API; uses fake tariff data only. */
final class ExtensionApiFakeStatement {
    public function __construct(private mixed $row) {}
    public function fetch(): mixed { return $this->row; }
}
function query(string $sql,array $params=[]): ExtensionApiFakeStatement {
    if(str_contains($sql,'FROM global_drivers WHERE national_code=?')){
        return new ExtensionApiFakeStatement($params[0]==='1000000001'?['national_code'=>'1000000001','first_name'=>'راننده','last_name'=>'آزمایشی','line_area'=>'خط ساختگی','vehicle_plate'=>'آزمایشی']:false);
    }
    throw new RuntimeException('Unexpected fake SQL: '.$sql);
}
function ascii_digits(string $value): string {
    return strtr($value,['۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9','٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9']);
}
function branches_ready(): bool { return true; }
function branch_require(int $tenant,int $actor,mixed $requested): int {
    if((int)$requested!==7)throw new RuntimeException('شعبه مجاز نیست.');return 7;
}
function branch_choices(int $tenant,int $actor): array { return [['id'=>7,'name'=>'شعبه آزمایشی']]; }
function normalize_invoice_service_ids(mixed $submitted): array {
    if(!is_array($submitted))throw new RuntimeException('خدمت نامعتبر است.');return array_values(array_unique(array_map('intval',$submitted)));
}
function normalize_invoice_extra_rows(mixed $titles,mixed $prices): array {
    $rows=[];foreach($titles as $i=>$title){if(trim((string)$title)!=='')$rows[]=['title'=>trim((string)$title),'price'=>(int)$prices[$i]];}return $rows;
}
function effective_service_rows(int $tenant,string $date,array $selected=[]): array {
    $rows=[['id'=>3,'title'=>'خدمت ساختگی','price'=>850000]];
    return $selected?array_values(array_filter($rows,static fn($r)=>in_array($r['id'],$selected,true))):$rows;
}
function invoice_payment_rows(array $posted,int $total,bool $partial=false,bool $credit=false): array {
    if(!$posted&&$partial)return [];
    $sum=0;foreach($posted as $row){$sum+=(int)$row['amount'];if($sum>$total)throw new RuntimeException('پرداخت بیشتر از مبلغ فاکتور است.');}
    if(!$partial&&$sum!==$total)throw new RuntimeException('مبلغ پرداخت کامل نیست.');return $posted;
}
function invoice_checked_sum(int $a,int $b): int { return $a+$b; }
function sum_invoice_line_amounts(array $rows): int { return array_sum(array_map(static fn($r)=>(int)$r['price'],$rows)); }
require dirname(__DIR__).'/src/extension_invoice_api.php';

$powSeed=str_repeat('a',64);$powCounter='';
for($counter=0;$counter<2000000;$counter++)if(extension_api_pow_valid($powSeed,(string)$counter,18)){$powCounter=(string)$counter;break;}
if($powCounter===''||!extension_api_pow_valid($powSeed,$powCounter,18)||extension_api_pow_valid($powSeed,(string)((int)$powCounter+1),24))
    throw new RuntimeException('Extension proof-of-work validation failed.');
if(extension_api_pow_valid($powSeed,'-1',18)||extension_api_pow_valid('bad',$powCounter,18)||extension_api_pow_valid($powSeed,$powCounter,17))
    throw new RuntimeException('Extension proof-of-work accepted malformed inputs.');
echo "PASS: extension proof-of-work validates difficulty and rejects malformed counters\n";

$input=['nationalCode'=>'۱۰۰۰۰۰۰۰۰۱','driverName'=>'نام مبدأ','date'=>date('Y-m-d'),'branchId'=>7,'serviceIds'=>['3'],'extras'=>[],
    'payments'=>[],'allowPartial'=>true,'newDriver'=>[]];
$quote=extension_api_quote(11,22,$input);
if($quote['driverName']!=='راننده آزمایشی'||$quote['total']!==850000||$quote['branchName']!=='شعبه آزمایشی'||!preg_match('/^[a-f0-9]{64}$/D',$quote['quoteDigest']))
    throw new RuntimeException('Extension API quote did not use authoritative driver, branch and tariff values.');
$input['serviceIds']=['4'];
$rejected=false;try{extension_api_quote(11,22,$input);}catch(RuntimeException){$rejected=true;}
if(!$rejected)throw new RuntimeException('Extension API accepted a service outside the tenant tariff list.');
$input['serviceIds']=['3'];$input['branchId']=8;$rejected=false;
try{extension_api_quote(11,22,$input);}catch(RuntimeException){$rejected=true;}
if(!$rejected)throw new RuntimeException('Extension API accepted an unauthorized branch.');
$rejected=false;try{extension_api_driver(11,'1111111111');}catch(RuntimeException){$rejected=true;}
if(!$rejected)throw new RuntimeException('Extension API accepted an invalid national-code checksum.');
echo "PASS: extension quote uses fake authoritative tariff/driver data and denies invalid branch/service/ID\n";
