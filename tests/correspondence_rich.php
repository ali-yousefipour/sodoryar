<?php
declare(strict_types=1);
require __DIR__.'/../src/correspondence_rich.php';
$r=correspondence_clean_html('<p onclick="x()"><b>سلام</b><script>x()</script><img src="https://evil.invalid/a"><a href="javascript:x()">پیوند</a></p>');
if($r['html']!=='<p><b>سلام</b>پیوند</p>'||$r['plain']!=='سلامپیوند')throw new RuntimeException('Unsafe HTML sanitizer result');
$r=correspondence_clean_html('<p style="text-align:center;color:red">متن</p>');
if($r['html']!=='<p class="letter-align-center">متن</p>')throw new RuntimeException('Allowlist alignment failed');
echo "Rich HTML sanitizer passed.\n";

require __DIR__.'/../src/correspondence_files.php';
$word=correspondence_word_rich('<p class="letter-align-center"><b>سلام</b> <i>متن</i></p><ul><li>آیتم</li></ul><table><tr><td>سلول</td></tr></table>');
foreach(['<w:b/>','<w:i/>','<w:jc w:val="center"/>','<w:tbl>','سلول','• '] as $part)if(!str_contains($word,$part))throw new RuntimeException('Word rich formatting lost: '.$part);
$doc=new DOMDocument();
if(!$doc->loadXML('<w:body xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'.$word.'</w:body>',LIBXML_NONET))throw new RuntimeException('Invalid Word XML');
echo "Rich Word formatting passed.\n";
