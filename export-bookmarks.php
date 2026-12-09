<?php
require __DIR__ . '/app/bootstrap.php';
$user = require_auth();
$uid = (int)$user['id'];
if(!module_user_can($db,$uid,'links','view')){http_response_code(403);exit('دسترسی به پیوندها مجاز نیست.');}
$stmt = $db->prepare('SELECT * FROM links WHERE user_id=? ORDER BY folder,title');
$stmt->execute([$uid]);
$rows = $stmt->fetchAll();
header('Content-Type: text/html; charset=UTF-8');
header('Content-Disposition: attachment; filename="mininote-bookmarks-' . date('Y-m-d') . '.html"');
header('Cache-Control: private, no-store');
echo "<!DOCTYPE NETSCAPE-Bookmark-file-1>\n";
echo "<META HTTP-EQUIV=\"Content-Type\" CONTENT=\"text/html; charset=UTF-8\">\n";
echo "<TITLE>MiniNote Bookmarks</TITLE>\n<H1>MiniNote Bookmarks</H1>\n<DL><p>\n";
$folder = null;
foreach ($rows as $r) {
    $current = trim((string)$r['folder']);
    if ($current !== $folder) {
        if ($folder !== null) echo "    </DL><p>\n";
        $folder = $current;
        $label = $folder !== '' ? $folder : 'بدون پوشه';
        echo '    <DT><H3>' . e($label) . "</H3>\n    <DL><p>\n";
    }
    echo '        <DT><A HREF="' . e($r['url']) . '">' . e($r['title']) . "</A>\n";
}
if ($folder !== null) echo "    </DL><p>\n";
echo "</DL><p>\n";
exit;
