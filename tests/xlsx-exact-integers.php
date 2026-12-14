<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/reporting.php';
if(($argv[1]??'')==='--emit'){
    $rows=static function(): Generator {
        yield ['500000','=SUM(1,1)'];yield ['1234567890123456789','شرح نسبتاً بلند برای تنظیم خودکار عرض'];
        for($i=0;$i<12000;$i++)yield [(string)$i,'سند آزمایشی '.(string)$i];
        yield ['500000','جمع کل'];
    };
    $items=static function(): Generator {yield ['1000000001'];};
    export_excel_xlsx('precision',['مبلغ','توضیحات'],$rows,[0],[['name'=>'ریز اقلام','headers'=>['شماره سند'],'rows'=>$items,'numeric'=>[0]]],
        'گزارش نمونه','فهرست هزینه‌ها',['گزارش هزینه‌های شرکت','شرکت آزمایشی | بازه','زمان تهیه | فیلترها'],true);
}
$process=proc_open([PHP_BINARY,'-c',php_ini_loaded_file(),__FILE__,'--emit'],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
if(!is_resource($process))throw new RuntimeException('Could not start XLSX fixture');
fclose($pipes[0]);$bytes=stream_get_contents($pipes[1]);$errors=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
if(proc_close($process)!==0)throw new RuntimeException('XLSX fixture failed: '.$errors);
$path=tempnam(sys_get_temp_dir(),'sodoryar_exact_');file_put_contents($path,$bytes);
try{
    $zip=new ZipArchive();if($zip->open($path)!==true)throw new RuntimeException('XLSX archive invalid');
    $sheet=$zip->getFromName('xl/worksheets/sheet1.xml');$items=$zip->getFromName('xl/worksheets/sheet2.xml');$workbook=$zip->getFromName('xl/workbook.xml');$zip->close();
    if(!str_contains($sheet,'t="n"><v>500000</v>')||!str_contains($sheet,'t="inlineStr"><is><t xml:space="preserve">1234567890123456789</t>'))throw new RuntimeException('XLSX rounded a financial integer or lost ordinary numeric cells');
    if(!str_contains($sheet,'rightToLeft="1"')||!str_contains($sheet,'pane ySplit="4" topLeftCell="A5"')||!str_contains($sheet,'autoFilter ref="A4:B12006"')||!str_contains($sheet,'<row r="12007">'))throw new RuntimeException('XLSX lost RTL, frozen headings, large result rows or the totals-safe filter range');
    if(!str_contains($sheet,'<mergeCell ref="A1:B1"/>')||str_contains($sheet,'<f>'))throw new RuntimeException('XLSX title rows or formula-injection protection failed');
    if(!str_contains($items,'t="n"><v>1000000001</v>')||!str_contains($workbook,'name="ریز اقلام"'))throw new RuntimeException('XLSX generator rows or additional sheets failed');
    preg_match('/<col min="1" max="1" width="([0-9.]+)"/',$sheet,$firstWidth);preg_match('/<col min="2" max="2" width="([0-9.]+)"/',$sheet,$secondWidth);
    if(empty($firstWidth[1])||empty($secondWidth[1])||$firstWidth[1]===$secondWidth[1])throw new RuntimeException('XLSX columns are not auto-sized from their contents');
}finally{unlink($path);}
echo "PASS: streamed XLSX keeps exact amounts, RTL metadata, auto-sized columns, safe text and multiple sheets\n";
