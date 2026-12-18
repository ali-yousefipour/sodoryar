<?php
declare(strict_types=1);

/** Render the typed/scanned letter composer without weakening the existing approval workflow. */
function correspondence_compose_render(string $scope,int $uid,int $id,?array $d,array $formPost,array $users,array $options,array $selected):void {
    $template=null;$templateId=(int)($_GET['template_id']??0);
    if(!$d&&!$formPost&&$templateId)$template=query('SELECT id,title,description,subject,body,body_html,abstract,priority,confidentiality,paper_circulation FROM correspondence_templates WHERE id=? AND scope_key=? AND user_id=?',[$templateId,$scope,$uid])->fetch()?:null;
    $forwardSourceId=(int)($d['forwarded_from_id']??$formPost['forwarded_from_id']??($_GET['forward']??0));
    $requestedSourceId=(int)($_GET['reply']??0);if($requestedSourceId===0)$requestedSourceId=(int)($_GET['forward']??0);
    $relatedSourceId=array_key_exists('related_id',$formPost)?(int)$formPost['related_id']:(int)($d['related_id']??0);
    $sourceId=$forwardSourceId?:$relatedSourceId?:$requestedSourceId;$sourceLetter=null;
    if(!$d&&$sourceId){
        try{$sourceLetter=correspondence_get($sourceId,$scope,$uid);if($sourceLetter['status']!=='issued')throw new RuntimeException('فقط نامه صادرشده را می‌توان پاسخ داد یا پیرو کرد.');}
        catch(RuntimeException $ex){echo '<p class="notice" role="alert">'.e($ex->getMessage()).'</p>';return;}
    }
    $forwarding=$forwardSourceId>0;
    $letterKind=(string)($formPost['letter_kind']??$d['letter_kind']??$_GET['kind']??'outgoing');if(!in_array($letterKind,['internal','outgoing'],true))$letterKind='outgoing';
    $compositionMode=(string)($formPost['composition_mode']??$d['composition_mode']??$_GET['mode']??'typed');if(!in_array($compositionMode,['typed','scanned'],true))$compositionMode='typed';
    $prefix=$forwarding?'ارجاع: ':'پاسخ: ';
    $subject=(string)($formPost['subject']??$d['subject']??$template['subject']??($sourceLetter?$prefix.$sourceLetter['subject']:''));
    $abstract=(string)($formPost['abstract']??$d['abstract']??$template['abstract']??($forwarding?($sourceLetter['abstract']??''):''));
    $priority=(string)($formPost['priority']??$d['priority']??$template['priority']??'normal');if(!in_array($priority,['normal','urgent','immediate'],true))$priority='normal';
    $confidentiality=(string)($formPost['confidentiality']??$d['confidentiality']??$template['confidentiality']??($sourceLetter['confidentiality']??'normal'));
    if(!in_array($confidentiality,['normal','confidential','secret'],true)||($confidentiality!=='normal'&&!can('automation.view_confidential')))$confidentiality='normal';
    $paperCirculation=(string)($formPost['paper_circulation']??$d['paper_circulation']??$template['paper_circulation']??'0')==='1';
    $privateNote=is_string($formPost['personal_note']??null)?$formPost['personal_note']:($d?correspondence_private_note($id,$uid):'');
    $editorInitial=is_string($formPost['body_html']??null)?$formPost['body_html']:($template['body_html']??($forwarding&&$sourceLetter?correspondence_rich_html($sourceLetter):null));
    $editorPlain=is_string($formPost['body']??null)?$formPost['body']:($template['body']??($forwarding&&$sourceLetter?$sourceLetter['body']:null));
    $relatedId=(int)($formPost['related_id']??$d['related_id']??$sourceId);
    if(!$d&&!$formPost&&isset($_GET['reply'])&&$sourceLetter){
        $replyTarget=$sourceLetter['sender_scope']===$scope?'u:'.$sourceLetter['created_by']:'s:'.$sourceLetter['sender_scope'];
        if(isset($options[$replyTarget]))$selected['to']=[$replyTarget];
    }
    $dueValue=(string)($formPost['due_at']??($d&&$d['due_at']?jalali_datetime($d['due_at'],true):''));
    $relatedRows=query('SELECT d.id,d.number,d.subject FROM correspondences d JOIN correspondence_mailbox m ON m.correspondence_id=d.id WHERE '.correspondence_access_sql().' AND d.status=\'issued\' AND m.deleted_at IS NULL ORDER BY d.issued_at DESC,d.id DESC LIMIT 50',[$scope,$uid,can('automation.view_confidential')?1:0])->fetchAll();
    if($relatedId>0&&!array_filter($relatedRows,fn($row)=>(int)$row['id']===$relatedId)){
        try{$selectedRelated=correspondence_get($relatedId,$scope,$uid);if($selectedRelated['status']==='issued')$relatedRows[]=['id'=>$selectedRelated['id'],'number'=>$selectedRelated['number'],'subject'=>$selectedRelated['subject']];else $relatedId=0;}
        catch(RuntimeException){$relatedId=0;}
    }
    $kindLabel=$letterKind==='internal'?'نامه داخلی بدون شماره دبیرخانه':'نامه رسمی صادره با شماره دبیرخانه';$modeLabel=$compositionMode==='scanned'?'سند اسکن‌شده':'متن تایپ‌شده';
    echo '<section class="card correspondence-compose-card"><div class="correspondence-section-heading"><div><span class="correspondence-eyebrow">'.($d?'پیش‌نویس':'شروع مکاتبه').'</span><h2>'.($d?'ویرایش پیش‌نویس':'نامه جدید').'</h2><div class="correspondence-compose-context"><span>'.e($kindLabel).'</span><span>'.e($modeLabel).'</span><a href="?page=correspondence&amp;box=new&amp;tab=types">تغییر نوع</a></div></div><p class="muted">مشخصات نامه و متن را تکمیل کنید. ذخیره، نامه را وارد گردش تأیید نمی‌کند.</p></div>';
    echo '<nav class="correspondence-compose-actions" aria-label="اقدامات نامه"><button form="correspondenceComposer" name="action" value="save">ذخیره</button><button type="button" class="secondary" data-letter-preview>پیش‌نمایش</button>';
    if($d)echo '<a class="button-link secondary" href="#correspondence-compose-history">سابقه</a><a class="button-link secondary" href="#correspondenceApproval">ثبت اقدام</a><a class="button-link secondary" href="#correspondenceApproval">ارسال</a><a class="button-link secondary" href="#correspondenceAttachments">پیوست</a>';
    else echo '<button type="button" class="secondary" disabled title="پس از ذخیره پیش‌نویس فعال می‌شود">سابقه</button><button type="button" class="secondary" disabled title="پس از ذخیره پیش‌نویس فعال می‌شود">ثبت اقدام</button><button type="button" class="secondary" disabled title="پس از ذخیره پیش‌نویس فعال می‌شود">ارسال</button><button type="button" class="secondary" disabled title="پس از ذخیره پیش‌نویس فعال می‌شود">پیوست</button>';
    echo '</nav><form method="post" id="correspondenceComposer" data-correspondence-composer class="correspondence-compose-form">'.csrf_field().'<input type="hidden" name="action" value="save"><input type="hidden" name="id" value="'.($d?$id:0).'"><input type="hidden" name="revision" value="'.(int)($d['revision']??0).'"><input type="hidden" name="forwarded_from_id" value="'.$forwardSourceId.'"><input type="hidden" name="letter_kind" value="'.e($letterKind).'">'.'<input type="hidden" name="composition_mode" value="'.e($compositionMode).'">'.($compositionMode==='scanned'?'<p class="notice wide">پس از ذخیره پیش‌نویس، تصویر سند را از بخش «پیوست‌ها» بارگذاری کنید.</p>':'');
    echo '<div class="correspondence-compose-tabs" role="tablist" aria-label="بخش‌های فرم نامه"><button type="button" role="tab" id="letterDetailsTab" data-correspondence-tab="details" aria-controls="letterDetails" aria-selected="true" tabindex="0">مشخصات نامه</button><button type="button" role="tab" id="letterBodyTab" data-correspondence-tab="body" aria-controls="letterBody" aria-selected="false" tabindex="-1">متن نامه</button></div>';
    echo '<section id="letterDetails" role="tabpanel" aria-labelledby="letterDetailsTab" class="correspondence-compose-pane"><label class="correspondence-subject-field">موضوع نامه<input name="subject" maxlength="250" required value="'.e($subject).'" autocomplete="off"></label><label class="correspondence-summary-field">چکیده نامه<textarea name="abstract" rows="3" maxlength="2000" placeholder="خلاصه‌ای برای مشاهده سریع در کارتابل">'.e($abstract).'</textarea></label>';
    echo '<div class="correspondence-recipient-grid">';
    foreach(['to'=>'گیرندگان اصلی','cc'=>'رونوشت'] as $field=>$caption){
        $selectId='correspondence-'.($field==='to'?'recipients':'copies');$helpId=$selectId.'Help';
        echo '<fieldset class="correspondence-recipient-picker"><legend>'.e($caption).'</legend><label for="'.$selectId.'Search">جست‌وجو در فهرست</label><input id="'.$selectId.'Search" type="search" data-correspondence-recipient-search placeholder="نام کاربر یا دبیرخانه" autocomplete="off"><select id="'.$selectId.'" name="'.$field.'[]" multiple size="6" aria-describedby="'.$helpId.'" data-correspondence-recipient-list>';
        foreach($options as $key=>$option)echo '<option value="'.e($key).'" data-confidential="'.($option['confidential']?'1':'0').'" '.(in_array($key,$selected[$field],true)?'selected':'').'>'.e($option['label']).'</option>';
        echo '</select><small id="'.$helpId.'">چند نفر را هم‌زمان انتخاب کنید. با جست‌وجو، فهرست محدود می‌شود.</small><span class="correspondence-recipient-count" role="status" aria-live="polite"></span></fieldset>';
    }
    echo '</div><div class="correspondence-compose-settings"><fieldset class="correspondence-choice-field"><legend>فوریت</legend><div class="correspondence-choice-list">';
    foreach(['normal'=>'عادی','urgent'=>'فوری','immediate'=>'آنی'] as $value=>$label)echo '<label><input type="radio" name="priority" value="'.e($value).'" '.($priority===$value?'checked':'').'><span>'.e($label).'</span></label>';
    echo '</div></fieldset><fieldset class="correspondence-choice-field"><legend>محرمانگی</legend><div class="correspondence-choice-list">';
    $confidentialityOptions=['normal'=>'عادی'];if(can('automation.view_confidential'))$confidentialityOptions+=['confidential'=>'محرمانه','secret'=>'سری'];
    foreach($confidentialityOptions as $value=>$label)echo '<label><input type="radio" name="confidentiality" value="'.e($value).'" data-correspondence-confidentiality '.($confidentiality===$value?'checked':'').'><span>'.e($label).'</span></label>';
    echo '</div><small>نامه محرمانه یا سری فقط برای کاربران دارای مجوز قابل مشاهده است.</small></fieldset><fieldset class="correspondence-choice-field"><legend>گردش نامه</legend><label class="correspondence-checkbox"><input type="checkbox" name="paper_circulation" value="1" '.($paperCirculation?'checked':'').'><span>گردش کاغذی دارد</span></label><label>مهلت پاسخ (شمسی)<input name="due_at" inputmode="numeric" placeholder="۱۴۰۵/۰۹/۳۰" value="'.e($dueValue).'" autocomplete="off"></label></fieldset></div>';
    echo '<label class="correspondence-relation-field">عطف / پیرو<select name="related_id"><option value="0">بدون نامه مرتبط</option>';
    foreach($relatedRows as $relatedRow){$relationNumber=$relatedRow['number']?fa_digits($relatedRow['number']):'بدون شماره';echo '<option value="'.(int)$relatedRow['id'].'" '.($relatedId===(int)$relatedRow['id']?'selected':'').'>'.e($relationNumber.' · '.$relatedRow['subject']).'</option>';}
    echo '</select><small>در پاسخ یا ارجاع، نامه مرتبط به‌صورت خودکار انتخاب شده است.</small></label><label class="correspondence-private-note">یادداشت شخصی<textarea name="personal_note" rows="3" maxlength="2000" placeholder="فقط شما این یادداشت را می‌بینید">'.e($privateNote).'</textarea><small>این یادداشت جدا از نامه نگهداری می‌شود و به گیرندگان یا نسخهٔ رسمی نمی‌رسد.</small></label><details class="correspondence-save-template"><summary>ذخیره محتوای این نامه به‌عنوان قالب شخصی</summary><div class="form-grid"><label>عنوان قالب<input name="template_title" maxlength="120" value="'.e($template['title']??$subject).'"></label><label>شرح کوتاه<input name="template_description" maxlength="500" value="'.e($template['description']??'').'"></label></div><button class="secondary" name="action" value="template_save">ذخیره قالب</button></details><div class="correspondence-form-actions"><button name="action" value="save">ذخیره پیش‌نویس</button><a class="button-link secondary" href="?page=correspondence">بازگشت به کارتابل</a></div></section>';
    echo '<section id="letterBody" role="tabpanel" aria-labelledby="letterBodyTab" class="correspondence-compose-pane" hidden>';correspondence_rich_editor($d,$editorInitial,is_string($editorPlain)?$editorPlain:null);echo '<div class="correspondence-form-actions"><button name="action" value="save">ذخیره پیش‌نویس</button><button type="button" class="secondary" data-letter-preview>پیش‌نمایش</button></div></section></form></section>';
    if($d)correspondence_attachment_panel($d,$scope,$uid);
    if($d){
        echo '<details class="card correspondence-compose-history" id="correspondence-compose-history"><summary>سابقه نامه</summary><div>';
        $history=query("SELECT event_type,detail,created_at FROM correspondence_events WHERE correspondence_id=? AND (visibility='shared' OR (scope_key=? AND (visibility='internal' OR (visibility='personal' AND actor_id=?)))) ORDER BY id DESC LIMIT 100",[$id,$scope,$uid])->fetchAll();
        $historyLabels=['saved'=>'ذخیره پیش‌نویس','submitted'=>'ارسال به گردش تأیید','approve'=>'تأیید','reject'=>'بازگشت برای اصلاح','issued'=>'صدور رسمی','referred'=>'ارجاع','completed'=>'اتمام اقدام','note'=>'یادداشت','withdrawn'=>'بازگشت به پیش‌نویس'];
        foreach($history as $event)echo '<p><time>'.e(jalali_datetime($event['created_at'])).'</time><strong>'.e($historyLabels[$event['event_type']]??$event['event_type']).'</strong>'.($event['detail']!==null&&$event['detail']!==''?'<span>'.e($event['detail']).'</span>':'').'</p>';
        if(!$history)echo '<p class="muted">هنوز سابقه‌ای برای این نامه ثبت نشده است.</p>';echo '</div></details>';
        echo '<section class="card correspondence-approval-box" id="correspondenceApproval"><h2>ثبت اقدام و گردش تأیید</h2><p>تأییدکنندگان انتخابی به ترتیب فهرست اقدام می‌کنند. بدون انتخاب، نامه برای صدور آماده می‌شود.</p><form method="post">'.csrf_field().'<input type="hidden" name="id" value="'.$id.'">';correspondence_select_users(array_filter($users,fn($u)=>(int)$u['id']!==$uid),'approvers');echo '<label>مسئول صدور';correspondence_select_users(array_filter($users,fn($u)=>correspondence_user_allowed($scope,(int)$u['id'],'automation.sign',$d['confidentiality']!=='normal')),'issuer_id',false,[$uid]);echo '</label><button name="action" value="submit">ارسال به گردش تأیید</button></form></section>';
    }
    echo '<dialog class="letter-preview-dialog" id="letterPreviewDialog" aria-labelledby="letterPreviewTitle"><div class="letter-preview-dialog__toolbar"><h2 id="letterPreviewTitle">پیش‌نمایش نامه</h2><button type="button" class="secondary" data-letter-preview-print>چاپ پیش‌نمایش</button><button type="button" class="secondary" data-letter-preview-close>بستن</button></div><article class="letter-preview-paper"><header><p data-preview-labels></p><h3 data-preview-subject></h3><p data-preview-abstract></p></header><div class="letter-preview-body" data-preview-body></div></article></dialog>';
}
