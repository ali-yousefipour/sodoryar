<?php
declare(strict_types=1);
require __DIR__.'/../src/correspondence_rich.php';
$r=correspondence_clean_html('<p onclick="x()"><b>سلام</b><script>x()</script><img src="https://evil.invalid/a"><a href="javascript:x()">پیوند</a></p>');
if($r['html']!=='<p><b>سلام</b>پیوند</p>'||$r['plain']!=='سلامپیوند')throw new RuntimeException('Unsafe HTML sanitizer result');
$r=correspondence_clean_html('<p style="text-align:center;color:red">متن</p>');
if($r['html']!=='<p class="letter-align-center">متن</p>')throw new RuntimeException('Allowlist alignment failed');
echo "Rich HTML sanitizer passed.\n";
