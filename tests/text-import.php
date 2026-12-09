<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}

require dirname(__DIR__).'/app/functions.php';
require dirname(__DIR__).'/app/text_import.php';

$items = parse_checklist_text("\xEF\xBB\xBFخریدها\r\n  - [x] نان\r\n  - [ ] شیر\r\nکار دیگر\r\n");
if (count($items) !== 4 || $items[0]['depth'] !== 0 || $items[1]['depth'] !== 1 ||
    $items[1]['content'] !== 'نان' || !$items[1]['done'] || $items[2]['done']) {
    throw new RuntimeException('Checklist text parsing failed');
}
foreach (["  فرزند بدون والد", "ریشه\n   فرزند", "ریشه\n  \tفرزند", "\xFF", str_repeat('x',262145)] as $invalid) {
    try { parse_checklist_text($invalid); }
    catch (InvalidArgumentException $e) { continue; }
    throw new RuntimeException('Invalid checklist text was accepted');
}
echo "Checklist text parsing passed\n";
