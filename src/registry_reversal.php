<?php
declare(strict_types=1);
function registry_reversal_ready():bool {
    try{query('SELECT 1 FROM registry_import_reversals LIMIT 0');return true;}
    catch(PDOException $e){if($e->getCode()==='42S02')return false;throw $e;}
}
function registry_reverse_latest(string $kind,int $job,string $reason):int {
    require_permission('imports.rollback');
    if(!is_super())throw new RuntimeException('بازیابی بانک مشترک فقط برای مدیر کل مجاز است.');
    if($kind!=='drivers')registry_reference_kind($kind);
    $reason=trim($reason);
    if($reason===''||mb_strlen($reason)>1000||!preg_match('//u',$reason))throw new RuntimeException('ثبت دلیل بازیابی الزامی است.');
    if(!registry_reversal_ready())throw new RuntimeException('مهاجرت ۰۴۴ لازم است.');
    $db=db();$db->beginTransaction();
    try{
        $state=query('SELECT reference_date,last_job_id FROM registry_import_state WHERE dataset=? FOR UPDATE',[$kind])->fetch();
        if(!$state||(int)$state['last_job_id']!==$job||$job<1)throw new RuntimeException('فقط آخرین عملیات هر مجموعه قابل بازیابی است.');
        if(query('SELECT 1 FROM registry_import_reversals WHERE job_id=?',[$job])->fetchColumn())throw new RuntimeException('این عملیات قبلاً بازیابی شده است.');
        $j=query('SELECT dataset,created_at FROM registry_import_jobs WHERE id=?',[$job])->fetch();
        if(!$j||$j['dataset']!==$kind)throw new RuntimeException('عملیات نامعتبر است.');
        $isDriver=$kind==='drivers';
        $rows=$isDriver?query('SELECT national_code identity_key,before_data,after_data FROM registry_import_changes WHERE job_id=? ORDER BY national_code',[$job])->fetchAll():query('SELECT identity_key,before_data,after_data FROM registry_reference_changes WHERE job_id=? ORDER BY identity_key',[$job])->fetchAll();
        if(!$rows)throw new RuntimeException('سوابق تغییر یافت نشد.');
        foreach($rows as $row){
            $key=$row['identity_key'];$before=$row['before_data']!==null?json_decode($row['before_data'],true,32,JSON_THROW_ON_ERROR):null;$after=json_decode($row['after_data'],true,32,JSON_THROW_ON_ERROR);
            if($isDriver){
                $current=query('SELECT national_code,first_name,last_name,mobile,line_area,line_code,vehicle_plate,national_code_valid,source_name,imported_at,details_json FROM global_drivers WHERE national_code=? FOR UPDATE',[$key])->fetch();
                $fields=REGISTRY_IMPORT_FIELDS;
                if(!$current||array_intersect_key($current,array_flip($fields))!==$after||$current['source_name']!=='registry_import'||$current['imported_at']>$j['created_at'])throw new RuntimeException('رکورد تاکسیران بعد از ایمپورت تغییر کرده است؛ بازیابی متوقف شد.');
                // Prior metadata must be present; do not guess legacy snapshots.
                if($before===null){
                    if($current['details_json']!==null)throw new RuntimeException('رکورد دارای اطلاعات تکمیلی است؛ حذف خودکار مجاز نیست.');
                    query('DELETE FROM global_drivers WHERE national_code=?',[$key]);
                }else{
                    if(!array_key_exists('source_name',$before)||!array_key_exists('national_code_valid',$before))throw new RuntimeException('نسخه قبلی اطلاعات کافی برای بازیابی ایمن ندارد.');
                    query('UPDATE global_drivers SET first_name=?,last_name=?,mobile=?,line_area=?,line_code=?,vehicle_plate=?,national_code_valid=?,source_name=?,imported_at=? WHERE national_code=?',[$before['first_name'],$before['last_name'],$before['mobile'],$before['line_area'],$before['line_code'],$before['vehicle_plate'],$before['national_code_valid'],$before['source_name'],$before['imported_at'],$key]);
                }
            }else{
                $current=query('SELECT '.implode(',',REGISTRY_REFERENCE_FIELDS).',reference_date,updated_at FROM registry_reference_records WHERE dataset=? AND identity_key=? FOR UPDATE',[$kind,$key])->fetch();
                if(!$current||array_intersect_key($current,array_flip(REGISTRY_REFERENCE_FIELDS))!==$after||$current['reference_date']!==$state['reference_date']||$current['updated_at']>$j['created_at'])throw new RuntimeException('رکورد مرجع پس از ایمپورت تغییر کرده است.');
                if($before===null)query('DELETE FROM registry_reference_records WHERE dataset=? AND identity_key=?',[$kind,$key]);
                else{
                    if(!isset($before['reference_date']))throw new RuntimeException('نسخه قبلی اطلاعات کافی برای بازیابی ندارد.');
                    $data=[];foreach(REGISTRY_REFERENCE_FIELDS as $f)$data[]=$before[$f];
                    query('UPDATE registry_reference_records SET '.implode('=?,',REGISTRY_REFERENCE_FIELDS).'=?,reference_date=? WHERE dataset=? AND identity_key=?',[...$data,$before['reference_date'],$kind,$key]);
                }
            }
        }
        query('INSERT INTO registry_import_reversals(job_id,actor_id,reason,reversed_count) VALUES(?,?,?,?)',[$job,(int)user()['id'],$reason,count($rows)]);
        // Keep the highest accepted source date and job pointer, so old files cannot silently re-enter.
        audit('registry.import.reversed','job_id='.$job,null);
        $db->commit();return count($rows);
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}
function registry_reversal_panel(string $kind,?array $last):void {
    if(!$last||!registry_reversal_ready())return;
    $reversed=query('SELECT created_at,reversed_count FROM registry_import_reversals WHERE job_id=?',[$last['id']])->fetch();
    if($reversed){echo '<p class="notice">این عملیات در '.e(jalali_datetime($reversed['created_at'])).' بازیابی شده است؛ تاریخ مرجع جدیدتر برای ایمپورت بعدی لازم است.</p>';return;}
    if(!is_super()||!can('imports.rollback'))return;
    echo '<section class="card"><h3>بازیابی کنترل‌شده آخرین عملیات</h3><p>فقط در صورت عدم تغییر بعدی رکوردها انجام می‌شود. تاریخ مرجع به عقب برنمی‌گردد.</p><form method="post">'.csrf_field().'<input type="hidden" name="kind" value="'.e($kind).'"><input type="hidden" name="job_id" value="'.(int)$last['id'].'"><label>علت بازیابی<input name="reason" required maxlength="1000"></label><label><input type="checkbox" name="confirm_reversal" value="1" required> بازیابی آخرین عملیات را تأیید می‌کنم.</label><button name="action" value="reverse_import">بازیابی</button></form></section>';
}
