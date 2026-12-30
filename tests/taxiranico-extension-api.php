<?php
declare(strict_types=1);

/** Offline quote and input tests for the extension invoice API; uses fake tariff data only. */
final class ExtensionApiFakeStatement {
    public function __construct(private mixed $row) {}
    public function fetch(): mixed { return $this->row; }
}
function query(string $sql,array $params=[]): ExtensionApiFakeStatement {
    if(str_contains($sql,"FROM customers WHERE company_id=? AND driver_type='freight'")){
        return new ExtensionApiFakeStatement($params[1]==='1000000001'?['national_code'=>'1000000001','first_name'=>'راننده بار','last_name'=>'آزمایشی']:false);
    }
    if(str_contains($sql,'FROM global_drivers WHERE national_code=?')){
        return new ExtensionApiFakeStatement($params[0]==='1000000001'?['national_code'=>'1000000001','first_name'=>'راننده','last_name'=>'آزمایشی','line_area'=>'خط ساختگی','vehicle_plate'=>'آزمایشی']:false);
    }
    if(str_contains($sql,'FROM extension_access_tokens t JOIN')){
        if(!str_contains($sql,'t.user_id AS id'))throw new RuntimeException('Extension bearer lookup must select the token user ID as id.');
        $row=['token_hash'=>hash('sha256',str_repeat('a',64)),'user_id'=>22,'company_id'=>11,'auth_version'=>3,'expires_at'=>'2099-01-01 00:00:00',
            'full_name'=>'کاربر آزمایشی','role'=>'company_admin','is_active'=>1,'actual_company'=>11,'company_active'=>1,'current_version'=>3];
        $row['id']=22;
        return new ExtensionApiFakeStatement($row);
    }
    if(str_contains($sql,'UPDATE extension_access_tokens SET last_used_at='))return new ExtensionApiFakeStatement(false);
    throw new RuntimeException('Unexpected fake SQL: '.$sql);
}
function auth_version_ready(): bool { return true; }
function tenant_id(): int { return (int)(AuthRequestContext::extensionActor()['company_id']??0); }
function sodoryar_subscription_enforce(int $tenant): void {}
function can(string $permission): bool { return $permission==='invoices.create'; }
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
function effective_service_rows(int $tenant,string $date,array $selected=[],?int $branchId=null,string $driverType='taxi'): array {
    $rows=$driverType==='freight'?[['id'=>4,'title'=>'خدمت بار ساختگی','price'=>1250000]]:[['id'=>3,'title'=>'خدمت ساختگی','price'=>850000]];
    return $selected?array_values(array_filter($rows,static fn($r)=>in_array($r['id'],$selected,true))):$rows;
}
function freight_financial_ready(): bool { return true; }
function freight_workflows_enabled(int $tenant): bool { return $GLOBALS['fakeFreightEnabled']??true; }
function freight_driver_type(mixed $value,int $tenant): string {
    if(!in_array($value,['taxi','freight'],true)||($value==='freight'&&!freight_workflows_enabled($tenant)))throw new RuntimeException('Invalid fake driver type.');return $value;
}
function invoice_payment_rows(array $posted,int $total,bool $partial=false,bool $credit=false): array {
    if(!$posted&&$partial)return [];
    $sum=0;foreach($posted as $row){$sum+=(int)$row['amount'];if($sum>$total)throw new RuntimeException('پرداخت بیشتر از مبلغ فاکتور است.');}
    if(!$partial&&$sum!==$total)throw new RuntimeException('مبلغ پرداخت کامل نیست.');return $posted;
}
function invoice_checked_sum(int $a,int $b): int { return $a+$b; }
function sum_invoice_line_amounts(array $rows): int { return array_sum(array_map(static fn($r)=>(int)$r['price'],$rows)); }
require dirname(__DIR__).'/src/auth.php';
require dirname(__DIR__).'/src/extension_invoice_api.php';

$powSeed=str_repeat('a',64);$powCounter='';
for($counter=0;$counter<2000000;$counter++)if(extension_api_pow_valid($powSeed,(string)$counter,18)){$powCounter=(string)$counter;break;}
if($powCounter===''||!extension_api_pow_valid($powSeed,$powCounter,18)||extension_api_pow_valid($powSeed,(string)((int)$powCounter+1),24))
    throw new RuntimeException('Extension proof-of-work validation failed.');
if(extension_api_pow_valid($powSeed,'-1',18)||extension_api_pow_valid('bad',$powCounter,18)||extension_api_pow_valid($powSeed,$powCounter,17))
    throw new RuntimeException('Extension proof-of-work accepted malformed inputs.');
echo "PASS: extension proof-of-work validates difficulty and rejects malformed counters\n";

$_SERVER['HTTP_AUTHORIZATION']='Bearer '.str_repeat('a',64);$_SESSION=['user'=>['id'=>99,'company_id'=>44],'csrf'=>'unchanged'];$web=$_SESSION;
$actor=extension_api_bearer();
if($_SESSION!==$web||(int)(AuthRequestContext::extensionActor()['id']??0)!==22||tenant_id()!==11||(int)$actor['user_id']!==22)
    throw new RuntimeException('Extension bearer actor was not isolated from the preexisting web identity.');
unset($_SERVER['HTTP_AUTHORIZATION']);$_SESSION=[];
echo "PASS: extension bearer isolates the token user ID from the unchanged web session\n";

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

$GLOBALS['fakeFreightEnabled']=true;
$freightInput=['driverType'=>'freight','nationalCode'=>'1000000001','driverName'=>'نام مبدأ','date'=>date('Y-m-d'),'branchId'=>7,'serviceIds'=>['4'],'extras'=>[],
    'payments'=>[],'allowPartial'=>true,'newDriver'=>[]];
$freightQuote=extension_api_quote(11,22,$freightInput);
if($freightQuote['driverType']!=='freight'||$freightQuote['driverName']!=='راننده بار آزمایشی'||$freightQuote['total']!==1250000||$freightQuote['services'][0]['id']!==4)
    throw new RuntimeException('Extension freight quote did not stay within the freight customer and tariff set.');
$GLOBALS['fakeFreightEnabled']=false;$rejected=false;
try{extension_api_quote(11,22,$freightInput);}catch(RuntimeException){$rejected=true;}
if(!$rejected)throw new RuntimeException('Extension API allowed freight while tenant freight workflows were disabled.');
echo "PASS: extension freight quote uses separate fake driver and tariff data and respects tenant toggle\n";

