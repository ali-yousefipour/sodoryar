<?php
declare(strict_types=1);

function appointment_intake_ready(): bool {
    static $ready=null;
    if($ready===null)$ready=(int)query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('appointment_visitors','appointment_action_requests','sms_inbox_messages','appointment_sms_routes')")->fetchColumn()===4
        &&(int)query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND ((TABLE_NAME='appointments' AND COLUMN_NAME IN ('visitor_id','source','serving_by','queue_sequence')) OR (TABLE_NAME='appointment_branch_settings' AND COLUMN_NAME IN ('display_title','display_message','display_theme','display_count','audio_mode')) OR (TABLE_NAME='user_branch_assignments' AND COLUMN_NAME='appointment_booth'))")->fetchColumn()===10;
    return $ready;
}
function appointment_display_config(int $tenant,int $branch): array {
    $defaults=['display_title'=>'نوبت‌دهی مراجعین','display_message'=>'لطفاً پس از فراخوان به باجه مراجعه کنید.','display_theme'=>'teal','display_count'=>6,'audio_mode'=>'recorded'];
    if(!appointment_intake_ready())return $defaults;
    $row=query('SELECT display_title,display_message,display_theme,display_count,audio_mode FROM appointment_branch_settings WHERE company_id=? AND branch_id=?',[$tenant,$branch])->fetch();
    return $row?:$defaults;
}
function appointment_actor_valid(int $tenant,int $branch,int $actor): bool {
    $u=query('SELECT u.id,u.role FROM users u JOIN companies c ON c.id=u.company_id AND c.is_active=1 WHERE u.id=? AND u.company_id=? AND u.is_active=1',[$actor,$tenant])->fetch();
    if(!$u)return false;
    if(!in_array($u['role'],['company_admin','superadmin'],true)&&!in_array('invoices.create',effective_operator_permissions($actor,$tenant),true))return false;
    if(!query('SELECT 1 FROM branches WHERE company_id=? AND id=? AND is_active=1',[$tenant,$branch])->fetchColumn())return false;
    return in_array($u['role'],['company_admin','superadmin'],true)||(bool)query('SELECT 1 FROM user_branch_assignments WHERE company_id=? AND branch_id=? AND user_id=? AND is_active=1',[$tenant,$branch,$actor])->fetchColumn();
}
function appointment_booth(int $tenant,int $branch,int $actor): string {
    if(!appointment_intake_ready())return '۱';
    return (string)(query('SELECT appointment_booth FROM user_branch_assignments WHERE company_id=? AND branch_id=? AND user_id=? AND is_active=1',[$tenant,$branch,$actor])->fetchColumn()?:'۱');
}
function appointment_person_lookup(int $tenant,int $branch,string $code,string $type): ?array {
    if(!in_array($type,['visitor','taxi','freight'],true))throw new RuntimeException('نوع مراجعه‌کننده معتبر نیست.');
    $code=ascii_digits(trim($code));
    if(!preg_match('/^[0-9]{10}$/D',$code))throw new RuntimeException('کد ملی ده‌رقمی وارد کنید.');
    $p=query('SELECT first_name,last_name,mobile,national_code,driver_type FROM appointment_visitors WHERE company_id=? AND branch_id=? AND national_code=? AND driver_type=?',[$tenant,$branch,$code,$type])->fetch();
    if($p)return $p;
    if($type==='taxi')$p=query('SELECT first_name,last_name,mobile,national_code FROM global_drivers WHERE national_code=?',[$code])->fetch();
    elseif($type==='freight')$p=query("SELECT first_name,last_name,mobile,national_code FROM customers WHERE company_id=? AND driver_type='freight' AND national_code=?",[$tenant,$code])->fetch();
    else $p=false;
    if(!$p)return null;
    return $p+['driver_type'=>$type];
}
function appointment_person_input(int $tenant,int $branch,array $input): ?array {
    if(($input['person_mode']??'anonymous')==='anonymous')return null;
    $code=ascii_digits(trim((string)($input['national_code']??'')));
    $type=(string)($input['driver_type']??'visitor');
    $found=appointment_person_lookup($tenant,$branch,$code,$type);
    if($found)return $found;
    $first=trim((string)($input['first_name']??''));$last=trim((string)($input['last_name']??''));
    $mobile=ascii_digits(trim((string)($input['mobile']??'')));
    if($first===''||mb_strlen($first)>100||mb_strlen($last)>100||($mobile!==''&&!preg_match('/^09[0-9]{9}$/D',$mobile)))throw new RuntimeException('نام و اطلاعات معتبر مراجعه‌کننده جدید را وارد کنید.');
    return ['first_name'=>$first,'last_name'=>$last,'national_code'=>$code,'mobile'=>$mobile,'driver_type'=>$type];
}
function appointment_attach_person(int $tenant,int $branch,int $id,array $options): void {
    if(!$options)return;
    if(!appointment_intake_ready())throw new RuntimeException('ابتدا مهاجرت ۰۶۵ نوبت‌دهی را اجرا کنید.');
    $person=$options['person']??null;$visitor=null;
    if($person){
        $mobile=trim((string)($person['mobile']??''));
        if($mobile!==''){try{$mobile=normalize_invoice_driver_mobile($mobile);}catch(RuntimeException){$mobile='';}}
        $national=ascii_digits((string)($person['national_code']??''));if(!preg_match('/^[0-9]{10}$/D',$national))$national='';
        query('INSERT INTO appointment_visitors(company_id,branch_id,driver_type,national_code,first_name,last_name,mobile) VALUES(?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)',
            [$tenant,$branch,$person['driver_type'],$national?:null,$person['first_name'],$person['last_name'],$mobile?:null]);
        $visitor=(int)db()->lastInsertId();
    }
    query('UPDATE appointments SET visitor_id=?,source=? WHERE id=? AND company_id=? AND branch_id=?',[$visitor,($options['source']??'manual')==='sms'?'sms':'manual',$id,$tenant,$branch]);
}
function appointment_lookup_api(int $tenant): never {
    require_permission('invoices.create');verify_csrf();
    header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store, private');
    try{
        if($_SERVER['REQUEST_METHOD']!=='POST')throw new RuntimeException('درخواست POST لازم است.');
        $branch=appointment_scope($tenant,$_POST['branch_id']??null);
        if(auth_rate_reserve('appointment-lookup',(string)user()['id'],60,60)===null){http_response_code(429);echo '{}';exit;}
        $person=appointment_person_lookup($tenant,$branch,(string)($_POST['national_code']??''),(string)($_POST['driver_type']??'visitor'));
        echo json_encode(['found'=>$person!==null,'person'=>$person],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
    }catch(Throwable){http_response_code(422);echo json_encode(['error'=>'جستجو انجام نشد؛ دسترسی شعبه و کد ملی را بررسی کنید.'],JSON_UNESCAPED_UNICODE);}
    exit;
}
function appointment_operator_snapshot(int $tenant): never {
    require_permission('invoices.create');verify_csrf();header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store, private');
    try{
        if($_SERVER['REQUEST_METHOD']!=='POST'||!appointment_intake_ready())throw new RuntimeException('صف آماده نیست.');
        $branch=appointment_scope($tenant,$_POST['branch_id']??null);
        if(auth_rate_reserve('appointment-live',(string)user()['id'],30,60)===null){http_response_code(429);echo '{}';exit;}
        $date=(new DateTimeImmutable('now',new DateTimeZone('Asia/Tehran')))->format('Y-m-d');
        $counts=query("SELECT SUM(status='waiting') waiting,SUM(status='called') called,SUM(status='serving') serving FROM appointments WHERE company_id=? AND branch_id=? AND queue_date=?",[$tenant,$branch,$date])->fetch();
        $rows=query("SELECT a.id,a.queue_number,a.status,a.booth,a.source,s.title service_title,CONCAT_WS(' ',v.first_name,v.last_name) visitor_name FROM appointments a JOIN appointment_services s ON s.id=a.service_id AND s.company_id=a.company_id AND s.branch_id=a.branch_id LEFT JOIN appointment_visitors v ON v.id=a.visitor_id AND v.company_id=a.company_id AND v.branch_id=a.branch_id WHERE a.company_id=? AND a.branch_id=? AND a.queue_date=? AND a.status IN ('waiting','called','serving') ORDER BY FIELD(a.status,'serving','called','waiting'),a.id LIMIT 300",[$tenant,$branch,$date])->fetchAll();
        echo json_encode(['counts'=>$counts,'rows'=>$rows,'booth'=>appointment_booth($tenant,$branch,(int)user()['id'])],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
    }catch(Throwable){http_response_code(422);echo json_encode(['error'=>'دریافت صف ممکن نیست؛ دسترسی شعبه یا اتصال را بررسی کنید.'],JSON_UNESCAPED_UNICODE);}
    exit;
}
function appointment_settings_save(int $tenant,int $branch,array $input): void {
    require_admin();
    $title=trim((string)($input['display_title']??''));$message=trim((string)($input['display_message']??''));
    $theme=(string)($input['display_theme']??'teal');$audio=(string)($input['audio_mode']??'recorded');$count=(int)($input['display_count']??6);
    if($title===''||mb_strlen($title)>120||mb_strlen($message)>240||!in_array($theme,['teal','navy','light','dark','blue'],true)||!in_array($audio,['recorded','speech'],true)||$count<1||$count>12)throw new RuntimeException('تنظیمات نمایشگر معتبر نیست.');
    $columns=(int)($input['display_columns']??3);if($columns<1||$columns>4)throw new RuntimeException('تعداد ستون‌ها باید بین ۱ و ۴ باشد.');
    query('UPDATE appointment_branch_settings SET display_title=?,display_message=?,display_theme=?,display_count=?,audio_mode=? WHERE company_id=? AND branch_id=?',[$title,$message,$theme,$count,$audio,$tenant,$branch]);
    if(appointment_display_ready()){
        query('UPDATE appointment_branch_settings SET display_columns=?,display_show_booth=? WHERE company_id=? AND branch_id=?',[$columns,isset($input['display_show_booth'])?1:0,$tenant,$branch]);
    }
    if(appointment_public_names_ready())query('UPDATE appointment_branch_settings SET display_show_person=? WHERE company_id=? AND branch_id=?',[isset($input['display_show_person'])?1:0,$tenant,$branch]);
    audit('appointment.settings',json_encode(['branch_id'=>$branch],JSON_THROW_ON_ERROR),$tenant);
}
function appointment_command(int $tenant,int $branch,int $actor,array $input): array {
    branch_require($tenant,$actor,$branch);
    $key=(string)($input['request_key']??'');
    if(!preg_match('/^[a-f0-9]{32}$/D',$key))throw new RuntimeException('شناسه درخواست منقضی است؛ صفحه را تازه‌سازی کنید.');
    $booth=trim((string)($input['booth']??appointment_booth($tenant,$branch,$actor)));
    $operation=(string)($input['operation']??'next');
    db()->beginTransaction();
    try{
        query('INSERT INTO appointment_action_requests(company_id,branch_id,actor_id,request_key) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE request_key=request_key',[$tenant,$branch,$actor,$key]);
        $saved=query('SELECT appointment_id FROM appointment_action_requests WHERE company_id=? AND branch_id=? AND actor_id=? AND request_key=? FOR UPDATE',[$tenant,$branch,$actor,$key])->fetchColumn();
        if($saved){$result=['id'=>(int)$saved,'duplicate'=>true];}
        elseif($operation==='issue'){
            $result=appointment_issue($tenant,$branch,$actor,(int)($input['service_id']??0),['person'=>appointment_person_input($tenant,$branch,$input)]);
        }else{
            $id=(int)($input['appointment_id']??0);
            if($operation==='next'){
                $params=[$tenant,$branch,(new DateTimeImmutable('now',new DateTimeZone('Asia/Tehran')))->format('Y-m-d')];
                $sql="SELECT id FROM appointments WHERE company_id=? AND branch_id=? AND queue_date=? AND status='waiting'";
                if((int)($input['service_id']??0)>0){$sql.=' AND service_id=?';$params[]=(int)$input['service_id'];}
                $id=(int)query($sql.' ORDER BY id LIMIT 1 FOR UPDATE',$params)->fetchColumn();
                if(!$id)throw new RuntimeException('برای این خدمت نوبت در انتظار وجود ندارد.');
                $operation='call';
            }
            appointment_transition($tenant,$branch,$actor,$id,$operation,$booth,(string)($input['reason']??''));
            $result=['id'=>$id];
        }
        query('UPDATE appointment_action_requests SET appointment_id=? WHERE company_id=? AND branch_id=? AND actor_id=? AND request_key=?',[$result['id'],$tenant,$branch,$actor,$key]);
        db()->commit();return $result;
    }catch(Throwable $e){if(db()->inTransaction())db()->rollBack();throw $e;}
}

function appointment_public_names_ready(): bool {
    static $ready=null;
    if($ready===null)$ready=(bool)query("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='appointment_branch_settings' AND COLUMN_NAME='display_show_person'")->fetchColumn();
    return $ready;
}
function appointment_display_people(array $rows,int $company,int $branch): array {
    $show=appointment_public_names_ready()&&(int)query('SELECT display_show_person FROM appointment_branch_settings WHERE company_id=? AND branch_id=?',[$company,$branch])->fetchColumn()===1;
    foreach($rows as &$row){
        if($show&&appointment_intake_ready()){
            $person=query('SELECT v.first_name,v.last_name FROM appointments a JOIN appointment_visitors v ON v.id=a.visitor_id AND v.company_id=a.company_id AND v.branch_id=a.branch_id WHERE a.company_id=? AND a.branch_id=? AND a.id=?',[$company,$branch,(int)$row['id']])->fetch();
            if($person){$name=trim($person['first_name'].' '.$person['last_name']);if($name!==''&&$name!=='مراجعه‌کننده')$row['person']=$name;}
        }
        // Public staff attribution comes from the scoped call/service audit, never a browser-supplied name.
        if(appointment_intake_ready()){
            $operator=query("SELECT u.full_name FROM appointment_events ev JOIN users u ON u.id=ev.actor_id AND u.company_id=ev.company_id AND u.is_active=1 WHERE ev.company_id=? AND ev.branch_id=? AND ev.appointment_id=? AND ev.to_status IN ('called','serving') ORDER BY ev.id DESC LIMIT 1",[$company,$branch,(int)$row['id']])->fetchColumn();
            if($operator)$row['operator']=(string)$operator;
        }
        if(isset($row['booth']))$row['booth']=fa_digits((string)$row['booth']);
        if(isset($row['number']))$row['number']=appointment_number_label((string)$row['number']);
        if(isset($row['queue_number']))$row['queue_number']=appointment_number_label((string)$row['queue_number']);
        unset($row['id']);
    }unset($row);
    return $rows;
}

/** Internal service prefixes remain durable; only the human-facing ticket number is shortened. */
function appointment_number_label(string $number): string {
    $ascii=ascii_digits($number);
    if(preg_match('/(?:^|[-_])([0-9]+)$/D',$ascii,$match))return fa_digits(ltrim($match[1],'0')?:'0');
    return fa_digits($number);
}
function appointment_booth_save(int $tenant,int $branch,int $actor,string $booth): void {
    require_admin();
    $booth=trim(ascii_digits($booth));
    if(!preg_match('/^[0-9]{1,4}$/D',$booth)||(int)$booth<1)throw new RuntimeException('شماره باجه باید عددی بین ۱ تا ۹۹۹۹ باشد.');
    if(!appointment_actor_valid($tenant,$branch,$actor))throw new RuntimeException('کاربر فعال و مجاز همین شعبه را انتخاب کنید.');
    query('INSERT INTO user_branch_assignments(company_id,user_id,branch_id,appointment_booth) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE appointment_booth=VALUES(appointment_booth)',[$tenant,$actor,$branch,(string)(int)$booth]);
    audit('appointment.booth',json_encode(['branch_id'=>$branch,'user_id'=>$actor],JSON_THROW_ON_ERROR),$tenant);
}
function appointment_public_guide(int $tenant,int $branch): string {
    $html='<section class="queue-guide" aria-labelledby="queueGuideTitle"><h2 id="queueGuideTitle">چگونه نوبت بگیریم؟</h2><p>برای دریافت نوبت حضوری، به اپراتور شعبه مراجعه کنید.</p>';
    if(appointment_intake_ready()&&function_exists('sms_settings_ready')&&sms_settings_ready()){
        $settings=sms_settings_public($tenant);
        $line=trim((string)($settings['provider_line']??''));
        if($settings&&!empty($settings['enabled'])&&$settings['connection_status']==='verified'&&preg_match('/^[+]?[0-9]{3,32}$/D',$line)&&(!$settings['expected_line']||$settings['expected_line']===$line)){
            $routes=query('SELECT r.sms_code,s.title FROM appointment_sms_routes r JOIN appointment_services s ON s.id=r.service_id AND s.company_id=r.company_id AND s.branch_id=r.branch_id AND s.is_active=1 WHERE r.company_id=? AND r.branch_id=? AND r.is_active=1 ORDER BY s.title',[$tenant,$branch])->fetchAll();
            $html.='<p>شماره سامانه پیامکی شرکت: <bdi class="queue-sms-line">'.e(fa_digits($line)).'</bdi></p>';
            if($routes){$html.='<p>برای نوبت پیامکی، فقط عدد خدمت را به شماره بالا ارسال کنید.</p><ul>';foreach($routes as $route)$html.='<li><span>'.e($route['title']).'</span><strong>عدد '.e(fa_digits($route['sms_code'])).'</strong></li>';$html.='</ul>';}
            else $html.='<p>دریافت نوبت پیامکی برای این شعبه هنوز فعال نشده است.</p>';
        }else $html.='<p>شماره پیامکی تأییدشده برای این شرکت تنظیم نشده است؛ نوبت را حضوری دریافت کنید.</p>';
    }
    return $html.'</section>';
}
