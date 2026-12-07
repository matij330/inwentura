<?php
declare(strict_types=1);
require __DIR__.'/../src/functions.php';
$n = 0;
function expect(bool $ok, string $name): void {
    global $n;
    if (!$ok) throw new RuntimeException('BŁĄD: '.$name);
    $n++;
}
foreach (['1'=>'1.00','1,25'=>'1.25','0.01'=>'0.01','00012.5'=>'12.50','9999999999999.99'=>'9999999999999.99'] as $input=>$output) {
    expect(quantity((string)$input) === $output, 'ilość '.$input);
}
foreach (['','0','0,00','-1','1e3','1,234','1.234','1,2.3','1 000','10000000000000','NaN'] as $input) {
    try { quantity($input); $rejected = false; }
    catch (InvalidArgumentException $e) { $rejected = true; }
    expect($rejected, 'odrzucenie '.$input);
}
expect(field(['partia'=>' 001/A/2026 '], 'partia',150)==='001/A/2026','zera i niestandardowa partia');
foreach (['', '   ', str_repeat('a',151), "A\nB"] as $part) {
    try { field(['partia'=>$part],'partia',150); $rejected=false; }
    catch (InvalidArgumentException $e) { $rejected=true; }
    expect($rejected,'błędna partia');
}
expect(h('<script>')==='&lt;script&gt;','kodowanie HTML');
$ids=[];
for($i=0;$i<1000;$i++) $ids[]=uuid();
expect(count(array_unique($ids))===1000,'różne identyfikatory');
expect((bool)preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',$ids[0]),'format UUID');
echo 'OK: '.$n." testów.\n";
