<?php
declare(strict_types=1);
require __DIR__.'/../src/correspondence_rich.php';
$r=correspondence_clean_html('<p onclick="x()"><b>سلام</b><script>x()</script><img src="https://evil.invalid/a"><a href="javascript:x()">پیوند</a></p>');
if($r['html']!=='<p><b>سلام</b>پیوند</p>'||$r['plain']!=='سلامپیوند')throw new RuntimeException('Unsafe HTML sanitizer result');
$r=correspondence_clean_html('<p style="text-align:center;color:red">متن</p>');
if($r['html']!=='<p class="letter-align-center">متن</p>')throw new RuntimeException('Allowlist alignment failed');
$r=correspondence_clean_html('<p style="text-align:center;direction:rtl;font-size:18pt;color:#1565c0;line-height:2;font-weight:bold">رنگ و اندازه</p><hr class="letter-page-break" onload="x()"><p style="background-image:url(javascript:alert(1))">امن</p>');
if($r['html']!=='<p class="letter-align-center letter-dir-rtl letter-size-18 letter-color-blue letter-line-relaxed"><strong>رنگ و اندازه</strong></p><hr class="letter-page-break"><p>امن</p>')throw new RuntimeException('Safe rich formatting or unsafe style filtering failed: '.$r['html']);
echo "Rich HTML sanitizer passed.\n";

require __DIR__.'/../src/correspondence_files.php';
$word=correspondence_word_rich('<p class="letter-align-center"><b>سلام</b> <i>متن</i></p><ul><li>آیتم</li></ul><table><tr><td>سلول</td></tr></table>');
$word=correspondence_word_rich('<p class="letter-align-center letter-size-18 letter-color-blue letter-highlight-yellow"><b>سلام</b> <i>متن</i></p><hr class="letter-page-break"><ul><li>آیتم</li></ul><table><tr><td>سلول</td></tr></table>');
foreach(['<w:b/>','<w:i/>','<w:jc w:val="center"/>','<w:sz w:val="36"/>','<w:color w:val="1565C0"/>','<w:highlight w:val="yellow"/>','<w:br w:type="page"/>','<w:tbl>','سلول','• '] as $part)if(!str_contains($word,$part))throw new RuntimeException('Word rich formatting lost: '.$part);
$doc=new DOMDocument();
if(!$doc->loadXML('<w:body xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'.$word.'</w:body>',LIBXML_NONET))throw new RuntimeException('Invalid Word XML');
echo "Rich Word formatting passed.\n";
