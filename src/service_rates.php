<?php
declare(strict_types=1);

/** Effective-date tariff history, never mutating previously issued invoice snapshots. */
function service_rates_ready(): bool {
    static $ready=null;
    if($ready===null) $ready=(bool)query("SHOW TABLES LIKE 'service_rate_versions'")->fetchColumn();
    return $ready;
}

function branch_service_rates_ready(): bool {
    static $ready=null;
    if($ready!==true) $ready=(int)query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='services' AND (COLUMN_NAME='catalog_key' OR (COLUMN_NAME='branch_id' AND IS_NULLABLE='NO'))")->fetchColumn()===2;
    return $ready;
}

function redirect_service_branch(int $branchId,string $message,string $driverType='taxi'): never {
    $_SESSION['flash']=$message;
    header('Location: ?page=services&branch_id='.$branchId.($driverType==='freight'?'&driver_type=freight':''));exit;
}

function effective_service_rows(int $tenant,string $date,array $selected=[],?int $branchId=null,string $driverType='taxi'): array {
    $parsed=DateTimeImmutable::createFromFormat('!Y-m-d',$date);
    if(!$parsed||$parsed->format('Y-m-d')!==$date) throw new RuntimeException('تاریخ تعرفه نامعتبر است.');
    if(!in_array($driverType,['taxi','freight'],true))throw new RuntimeException('نوع راننده برای فهرست خدمات معتبر نیست.');
    if(count($selected)>1000) throw new RuntimeException('تعداد خدمات انتخابی نامعتبر است.');
    $params=[];
    $sql='SELECT s.id,';
    if(service_rates_ready()){
        $sql.='COALESCE(rate.service_title,s.title) title,COALESCE(rate.rate,s.price) price';
        $join=' LEFT JOIN service_rate_versions rate ON rate.id=(
             SELECT rv.id FROM service_rate_versions rv
             WHERE rv.company_id=s.company_id AND rv.service_id=s.id AND rv.effective_from<=?
             ORDER BY rv.effective_from DESC,rv.id DESC LIMIT 1)';
        $params[]=$date;
    }else{
        $sql.='s.title,s.price';
        $join='';
    }
    $sql.=' FROM services s'.$join.' WHERE s.company_id=? AND s.driver_type=? AND s.is_active=1';
    array_push($params,$tenant,$driverType);
    if($branchId!==null){
        if(!branch_service_rates_ready())throw new RuntimeException('ابتدا مهاجرت ۰۶۱ تعرفه شعب را اجرا کنید.');
        $sql.=' AND s.branch_id=?';$params[]=$branchId;
    }
    if($selected){
        $sql.=' AND s.id IN ('.implode(',',array_fill(0,count($selected),'?')).')';
        $params=array_merge($params,$selected);
    }
    $sql.=' ORDER BY title,id';
    return query($sql,$params)->fetchAll();
}

function register_initial_service_rate(int $tenant,int $serviceId,int $actor,string $title,int $price): void {
    if(!service_rates_ready())return;
    query("INSERT INTO service_rate_versions(company_id,service_id,effective_from,service_title,rate,changed_by,reason)
        VALUES(?,?,'1000-01-01',?,?,?,'تعرفه اولیه خدمت')",[$tenant,$serviceId,$title,$price,$actor]);
}

/** Must be called inside an explicit database transaction after locking the tenant's service row. */
function update_service_with_rates(int $tenant,int $serviceId,string $title,int $price,int $active,
    string $jalaliEffective,string $reason,int $actor,?int $branchId=null): void {
    if(!db()->inTransaction()) throw new LogicException('Service update requires a transaction.');
    $old=query('SELECT id,title,price,is_active FROM services WHERE company_id=? AND id=?'.($branchId!==null?' AND branch_id=?':'').' FOR UPDATE',
        $branchId!==null?[$tenant,$serviceId,$branchId]:[$tenant,$serviceId])->fetch();
    if(!$old) throw new RuntimeException('خدمت متعلق به این شرکت نیست.');
    $changed=$title!==(string)$old['title'] || $price!==(int)$old['price'];
    if($changed && service_rates_ready()){
        if(mb_strlen($reason)<5||mb_strlen($reason)>500) throw new RuntimeException('دلیل تغییر تعرفه بین ۵ تا ۵۰۰ نویسه الزامی است.');
        $effective=$jalaliEffective!==''?jalali_to_gregorian_date($jalaliEffective):date('Y-m-d');
        if($effective<date('Y-m-d')) throw new RuntimeException('برای جلوگیری از تغییر نرخ اسناد تاریخی، تاریخ اثر تعرفه نمی‌تواند پیش از امروز باشد.');
        query('INSERT INTO service_rate_versions(company_id,service_id,effective_from,service_title,rate,changed_by,reason)
            VALUES(?,?,?,?,?,?,?)',[$tenant,$serviceId,$effective,$title,$price,$actor,$reason]);
        audit('service.rate.change',json_encode([
          'service_id'=>$serviceId,'effective_from'=>$effective,
          'old_title'=>$old['title'],'new_title'=>$title,
          'old_price'=>(int)$old['price'],'new_price'=>$price,'reason'=>$reason
        ],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
    }elseif($changed && !service_rates_ready()){
        throw new RuntimeException('برای تغییر تعرفه با حفظ تاریخچه، ابتدا مهاجرت ۰۲۰ را اجرا کنید.');
    }
    query('UPDATE services SET title=?,price=?,is_active=? WHERE id=? AND company_id=?',
        [$title,$price,$active,$serviceId,$tenant]);
    if($active!==(int)$old['is_active']){
        audit('service.activation.change',json_encode(['service_id'=>$serviceId,'is_active'=>$active],JSON_THROW_ON_ERROR));
    }
}

/** Replace the destination's active catalog with today's effective source rates. Caller owns the transaction. */
function copy_branch_service_rates(int $tenant,int $sourceBranch,int $targetBranch,int $actor,string $driverType='taxi'): int {
    if(!in_array($driverType,['taxi','freight'],true))throw new RuntimeException('فهرست خدمات معتبر نیست.');
    if(!db()->inTransaction())throw new LogicException('Branch tariff copy requires a transaction.');
    if(!branch_service_rates_ready()||!service_rates_ready())throw new RuntimeException('ابتدا مهاجرت ۰۶۱ تعرفه شعب را اجرا کنید.');
    if($sourceBranch===$targetBranch)throw new RuntimeException('شعبه مبدأ و مقصد باید متفاوت باشند.');
    $valid=query('SELECT id FROM branches WHERE company_id=? AND id IN (?,?) AND is_active=1 FOR UPDATE',[$tenant,$sourceBranch,$targetBranch])->fetchAll();
    if(count($valid)!==2)throw new RuntimeException('شعبه مبدأ یا مقصد فعال و متعلق به این شرکت نیست.');
    $today=date('Y-m-d');
    $source=query('SELECT s.catalog_key,s.id FROM services s WHERE s.company_id=? AND s.branch_id=? AND s.driver_type=? AND s.is_active=1 ORDER BY s.id FOR UPDATE',[$tenant,$sourceBranch,$driverType])->fetchAll();
    $sourceRates=effective_service_rows($tenant,$today,[],$sourceBranch,$driverType);
    $ratesById=array_column($sourceRates,null,'id');
    $target=query('SELECT id,catalog_key,is_active FROM services WHERE company_id=? AND branch_id=? AND driver_type=? FOR UPDATE',[$tenant,$targetBranch,$driverType])->fetchAll();
    $targetByKey=array_column($target,null,'catalog_key');
    $sourceKeys=[];$copied=0;
    foreach($source as $row){
        $key=(int)$row['catalog_key'];$sourceKeys[$key]=true;
        $rate=$ratesById[$row['id']]??null;
        if(!$rate)continue;
        if(isset($targetByKey[$key])){
            $id=(int)$targetByKey[$key]['id'];
            // A replacement discards pending target schedules; past rates and issued invoices stay intact.
            query('DELETE FROM service_rate_versions WHERE company_id=? AND service_id=? AND effective_from>?',[$tenant,$id,$today]);
            update_service_with_rates($tenant,$id,(string)$rate['title'],(int)$rate['price'],1,'','کپی تعرفه جاری از شعبه دیگر',$actor,$targetBranch);
            $current=effective_service_rows($tenant,$today,[$id],$targetBranch,$driverType)[0]??null;
            if(!$current||(string)$current['title']!==(string)$rate['title']||(int)$current['price']!==(int)$rate['price'])
                query('INSERT INTO service_rate_versions(company_id,service_id,effective_from,service_title,rate,changed_by,reason) VALUES(?,?,?,?,?,?,?)',[$tenant,$id,$today,$rate['title'],$rate['price'],$actor,'کپی تعرفه جاری از شعبه دیگر']);
        }else{
            query('INSERT INTO services(company_id,branch_id,catalog_key,driver_type,title,price,is_active) VALUES(?,?,?,?,?,?,1)',[$tenant,$targetBranch,$key,$driverType,$rate['title'],$rate['price']]);
            $id=(int)db()->lastInsertId();
            register_initial_service_rate($tenant,$id,$actor,(string)$rate['title'],(int)$rate['price']);
        }
        $copied++;
    }
    foreach($target as $row){
        if(!isset($sourceKeys[(int)$row['catalog_key']])&&(int)$row['is_active']===1)
            query('UPDATE services SET is_active=0 WHERE id=? AND company_id=? AND branch_id=?',[$row['id'],$tenant,$targetBranch]);
    }
    audit('service.branch.copy',json_encode(['source_branch_id'=>$sourceBranch,'target_branch_id'=>$targetBranch,'copied'=>$copied],JSON_THROW_ON_ERROR));
    return $copied;
}

function render_service_rate_history(int $tenant,int $serviceId): string {
    if(!service_rates_ready()) return 'تاریخچه تغییر تعرفه پس از اجرای مهاجرت ۰۲۰ فعال می‌شود.';
    $records=query('SELECT effective_from,service_title,rate,changed_by,reason,recorded_at
        FROM service_rate_versions WHERE company_id=? AND service_id=?
        ORDER BY effective_from DESC,id DESC LIMIT 30',[$tenant,$serviceId])->fetchAll();
    $result='';
    foreach($records as $record){
        $result.='<li>'.e(jalali_datetime($record['effective_from'],true)).' — '
           .e($record['service_title']).' — '.money_toman($record['rate'])
           .' — '.e($record['reason']).'</li>';
    }
    return $result===''?'تغییر تعرفه‌ای ثبت نشده است.':'<ol>'.$result.'</ol>';
}
