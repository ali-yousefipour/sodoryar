<?php
declare(strict_types=1);

/** Resolve the company's existing print template logo; never load a remote URL. */
function expense_pdf_company_logo(int $tenant): string {
    $logo=(string)query('SELECT logo_path FROM print_templates WHERE company_id=? ORDER BY is_default DESC,id DESC LIMIT 1',[$tenant])->fetchColumn();
    if(!preg_match('/^[a-f0-9]{32}\\.(png|jpg)$/D',$logo))return '';
    $path=dirname(__DIR__).'/uploads/template-logos/'.$logo;
    if(!is_file($path)||!is_readable($path)||filesize($path)>5242880)return '';
    $info=@getimagesize($path);
    if(!$info||!in_array($info['mime']??'',['image/png','image/jpeg'],true))return '';
    $bytes=file_get_contents($path);
    return $bytes===false?'':'data:'.$info['mime'].';base64,'.base64_encode($bytes);
}
function expense_report_pdf_bytes(array $context,string $table,string $format='A4-L'): string {
    $autoload=dirname(__DIR__).'/vendor/autoload.php';
    if(!is_file($autoload))throw new RuntimeException('کتابخانه PDF روی میزبان نصب نشده است.');
    require_once $autoload;
    $temp=dirname(__DIR__).'/storage/pdf-cache';
    if(!is_dir($temp)&&!mkdir($temp,0700,true)&&!is_dir($temp))throw new RuntimeException('مسیر موقت PDF در دسترس نیست.');
    $pdf=new \Mpdf\Mpdf([
        'mode'=>'utf-8','format'=>$format,'tempDir'=>$temp,'margin_top'=>22,'margin_bottom'=>18,
        'fontDir'=>[__DIR__.'/fonts'],
        'fontdata'=>['vazirmatn'=>['R'=>'Vazirmatn-Regular.ttf','B'=>'Vazirmatn-Bold.ttf','useOTL'=>0xFF,'useKashida'=>75]],
        'default_font'=>'vazirmatn','default_font_size'=>9,
    ]);
    $pdf->SetDirectionality('rtl');$pdf->SetTitle($context['title']);$pdf->SetAuthor($context['company']);
    if(($context['void']??false)){$pdf->SetWatermarkText('باطل‌شده');$pdf->showWatermarkText=true;}
    $pdf->SetHTMLHeader('<div style="font-family:vazirmatn;color:#26234d;text-align:right">'.e($context['company']).' | صدوریار</div>');
    $pdf->SetHTMLFooter('<div style="font-family:vazirmatn;text-align:center">صفحه {PAGENO} از {nbpg}</div>');
    $html='<html lang="fa" dir="rtl"><head><style>body{font-family:vazirmatn;direction:rtl;color:#173c3c}h1{font-size:16pt;color:#26234d}table{width:100%;border-collapse:collapse;direction:rtl}th,td{border:1px solid #d9e2e0;padding:6px;text-align:right;vertical-align:top}thead th,tfoot th{background:#ecebf4;color:#26234d}p{font-size:9pt}</style></head><body>';
    if(!empty($context['logo']))$html.='<img src="'.e($context['logo']).'" style="max-width:30mm;max-height:16mm" alt="">';
    $html.='<h1>'.e($context['title']).'</h1><p>'.e($context['company'].' | '.$context['branch'].' | '.$context['period']).'</p>';
    if(isset($context['generated']))$html.='<p>زمان تهیه: '.e($context['generated']).'</p>';
    if(isset($context['filters']))$html.='<p>فیلترها: '.e($context['filters']).'</p>';
    $html.=$table.'<p>واحد مبالغ تومان است.</p>'.($format==='A4-L'?'<p>خالص عملکرد پس از هزینه‌های جاری ثبت‌شده، سود خالص حسابداری نیست.</p>':'').'</body></html>';
    $pdf->WriteHTML($html);
    return $pdf->OutputBinaryData();
}
function expense_report_pdf(array $context,string $table): never {
    $bytes=expense_report_pdf_bytes($context,$table);
    header('Content-Type: application/pdf');header('Content-Disposition: attachment; filename="sodoryar-expenses.pdf"');
    header('Content-Length: '.strlen($bytes));header('Cache-Control: private, no-store');header('X-Content-Type-Options: nosniff');
    echo $bytes;exit;
}

/** Open the PDF in the browser's print viewer, independent of the application layout. */
function expense_print_pdf(int $tenant): never {
    require_permission('expenses.view');
    if(!expenses_ready())throw new RuntimeException('ساختار هزینه‌ها آماده نیست.');
    $detail=(int)($_GET['detail']??0);
    db()->beginTransaction();
    try {
        if($detail>0){
            [$scope,$args]=expense_scope($tenant);$args[]=$detail;
            $x=query('SELECT e.*,b.name branch_name,c.name category_name,u.full_name FROM expenses e JOIN branches b ON b.id=e.branch_id AND b.company_id=e.company_id JOIN expense_categories c ON c.id=e.category_id AND c.company_id=e.company_id JOIN users u ON u.id=e.created_by AND u.company_id=e.company_id WHERE '.$scope.' AND e.id=?',$args)->fetch();
            if(!$x){http_response_code(404);throw new RuntimeException('سند یافت نشد یا دسترسی مجاز نیست.');}
            $company=(string)query('SELECT name FROM companies WHERE id=?',[$tenant])->fetchColumn();
            $facts=expense_document_facts($tenant,[$x]);$f=$facts[$detail];
            $context=['title'=>'سند هزینه '.fa_digits($detail),'company'=>$company,'branch'=>$x['branch_name'],'period'=>jalali_datetime($x['expense_date'],true),'generated'=>jalali_datetime(date('Y-m-d H:i:s')),'void'=>$x['approval_status']==='void'];
            $metadata=['عنوان'=>$x['title'],'دسته‌بندی'=>$x['category_name'],'ثبت‌کننده'=>$x['full_name'],'تاریخ ثبت'=>jalali_datetime($x['created_at']),'وضعیت'=>expense_status($x['approval_status']),'وضعیت تسویه'=>expense_settlement_labels()[$f['settlement']]];
            if($x['reviewed_by']!==null){
                $reviewer=(string)query("SELECT full_name FROM users WHERE id=? AND (company_id=? OR role='superadmin')",[$x['reviewed_by'],$tenant])->fetchColumn();
                $metadata['بررسی‌کننده']=$reviewer?:'—';$metadata['تاریخ بررسی']=jalali_datetime($x['reviewed_at']);
            }
            $table='<table><tbody>';foreach($metadata as $label=>$value)$table.='<tr><th width="30%">'.e($label).'</th><td>'.e($value).'</td></tr>';$table.='</tbody></table><h3>اقلام هزینه</h3><table><thead><tr><th>ردیف</th><th>کالا / خدمت و شرح</th><th>تعداد</th><th>واحد</th><th>قیمت واحد</th><th>مبلغ</th></tr></thead><tbody>';
            $items=query('SELECT * FROM expense_items WHERE company_id=? AND expense_id=? ORDER BY id',[$tenant,$detail])->fetchAll();
            foreach($items as $i=>$it)$table.='<tr><td>'.e(fa_digits($i+1)).'</td><td>'.e($it['title']).'<br/>'.e($it['description']??'').'</td><td>'.e(money($it['quantity'])).'</td><td>'.e($it['unit']).'</td><td>'.e(money($it['unit_price'])).'</td><td>'.e(money($it['line_total'])).'</td></tr>';
            $table.='</tbody></table><table><tbody>';
            foreach(['جمع اقلام'=>$x['subtotal']??$x['total_amount'],'هزینه جانبی'=>$x['extra_amount']??0,'تخفیف'=>$x['discount_amount']??0,'مبلغ نهایی'=>$x['total_amount']] as $label=>$value)$table.='<tr><th>'.e($label).'</th><td>'.e(money_toman($value)).'</td></tr>';
            $table.='</tbody></table><p>مبلغ به حروف: '.e(toman_in_words($x['total_amount'])).'</p><h3>پرداخت‌ها</h3><table><thead><tr><th>روش</th><th>مبلغ</th><th>مرجع</th><th>وضعیت</th></tr></thead><tbody>';
            foreach(query('SELECT * FROM expense_payments WHERE company_id=? AND expense_id=? ORDER BY id',[$tenant,$detail])->fetchAll() as $p)$table.='<tr><td>'.e(expense_method($p['method'])).'</td><td>'.e(money($p['amount'])).'</td><td>'.e(display_financial_reference($p['tracking']??'')).'</td><td>'.($p['posted_at']===null?'غیرقطعی':'ثبت‌شده').'</td></tr>';
            $table.='</tbody></table><p>تسویه خالص: '.e(money_toman($f['settled'])).' | مانده قابل پرداخت: '.e(money_toman($f['due'])).' | برگشت واقعی: '.e(money_toman($f['returns'])).'</p><p>توضیحات: '.e($x['notes']??'—').'</p>';
            if(expense_workflow_ready()){
                $names=query('SELECT original_name FROM expense_attachments WHERE company_id=? AND expense_id=? ORDER BY id',[$tenant,$detail])->fetchAll(PDO::FETCH_COLUMN);
                if($names)$table.='<p>پیوست‌ها: '.e(implode('، ',$names)).'</p>';
            }
            $table.='<table style="page-break-inside:avoid"><tbody><tr><td height="70">نام و امضای ثبت‌کننده</td><td>نام و امضای مسئول مالی</td><td>امضای تأییدکننده / مهر شرکت</td></tr></tbody></table>';
            $format='A4';$filename='expense-'.$detail.'.pdf';
        }else{
            $filter=expense_list_filters($_GET);$rows=expense_rows($tenant,2001);
            if(count($rows)>2000)throw new RuntimeException('برای چاپ، بازه را به حداکثر ۲٬۰۰۰ سند محدود کنید.');
            $facts=expense_document_facts($tenant,$rows);[$totals]=expense_list_summary($rows,$facts);
            $context=expense_list_context($tenant,$filter);$records=[];
            foreach($rows as $i=>$x)$records[]=['row'=>fa_digits($i+1),'document_id'=>$x['id'],'date'=>$x['expense_date'],'title'=>$x['title'],'category'=>$x['category_name'],'branch'=>$x['branch_name'],'user'=>$x['full_name'],'method'=>$facts[$x['id']]['methods'],'status'=>$x['approval_status'],'amount'=>$x['total_amount']];
            $table=expense_center_table($records,['row'=>'ردیف','document_id'=>'سند','date'=>'تاریخ','title'=>'عنوان','category'=>'دسته‌بندی','branch'=>'شعبه','user'=>'ثبت‌کننده','method'=>'پرداخت','status'=>'وضعیت','amount'=>'مبلغ (تومان)'],['amount'=>$totals['registered']]);
            $table.='<h3>خلاصه مالی</h3><table><tbody>';
            foreach(expense_summary_labels() as $key=>$label)$table.='<tr><th>'.e($label).'</th><td>'.e(money($totals[$key])).'</td></tr>';
            $table.='</tbody></table>';$format='A4-L';$filename='expense-report.pdf';
        }
        $context['logo']=expense_pdf_company_logo($tenant);
        db()->commit();
    }catch(Throwable $ex){if(db()->inTransaction())db()->rollBack();throw $ex;}
    $bytes=expense_report_pdf_bytes($context,$table,$format);
    header('Content-Type: application/pdf');header('Content-Disposition: inline; filename="'.$filename.'"');header('Content-Length: '.strlen($bytes));header('Cache-Control: private, no-store');header('X-Content-Type-Options: nosniff');echo $bytes;exit;
}
