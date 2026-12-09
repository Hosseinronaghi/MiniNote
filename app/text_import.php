<?php
/** Parse a small UTF-8 checklist without executing or interpreting its content. */
function parse_checklist_text(string $text): array
{
    if ($text === '' || strlen($text) > 262144 || str_contains($text, "\0") || !preg_match('//u', $text)) {
        throw new InvalidArgumentException('فایل باید متن UTF-8 معتبر و حداکثر ۲۵۶ کیلوبایت باشد.');
    }
    $text = preg_replace('/^\xEF\xBB\xBF/', '', $text);
    $lines = preg_split('/\r\n|\n|\r/', $text);
    $items = [];
    $previousDepth = -1;
    foreach ($lines as $lineNumber => $line) {
        if (trim($line) === '') continue;
        if (!preg_match('/^( *)(.*)$/u', $line, $parts)) {
            throw new InvalidArgumentException('خط '.($lineNumber+1).': تورفتگی فقط با فاصله مجاز است.');
        }
        $spaces = strlen($parts[1]);
        if (preg_match('/^\s/u', $parts[2])) {
            throw new InvalidArgumentException('خط '.($lineNumber+1).': تورفتگی فقط با فاصله مجاز است.');
        }
        $depth = intdiv($spaces, 2);
        if ($spaces % 2 || $depth > 8 || $depth > $previousDepth + 1) {
            throw new InvalidArgumentException('خط '.($lineNumber+1).': هر سطح زیرشاخه باید دقیقاً دو فاصله تورفتگی داشته باشد.');
        }
        $content = trim($parts[2]);
        $content = preg_replace('/^(?:[-*+]\s+|\d+[.)]\s+)/u', '', $content);
        $done = false;
        if (preg_match('/^\[([ xX])\]\s*(.*)$/u', $content, $match)) {
            $done = strtolower($match[1]) === 'x';
            $content = trim($match[2]);
        }
        if ($content === '' || text_len($content) > 500) {
            throw new InvalidArgumentException('خط '.($lineNumber+1).': عنوان مورد باید بین ۱ تا ۵۰۰ نویسه باشد.');
        }
        $items[] = ['depth'=>$depth, 'content'=>$content, 'done'=>$done];
        if (count($items) > 500) throw new InvalidArgumentException('هر بار حداکثر ۵۰۰ مورد قابل ورود است.');
        $previousDepth = $depth;
    }
    if (!$items) throw new InvalidArgumentException('فایل موردی برای ورود ندارد.');
    return $items;
}

function import_checklist_text(PDO $db, int $uid, int $listId, array $items): void
{
    if (!owned_row($db, 'checklists', $listId, $uid)) throw new InvalidArgumentException('چک‌لیست پیدا نشد.');
    $db->beginTransaction();
    try {
        professional_snapshot_entity($db, $uid, 'checklist', $listId);
        $q = $db->prepare('SELECT COALESCE(MAX(position),-1)+1 FROM checklist_items WHERE checklist_id=? AND COALESCE(parent_item_id,0)=0');
        $q->execute([$listId]);
        $rootPosition = (int)$q->fetchColumn();
        $insert = $db->prepare('INSERT INTO checklist_items(checklist_id,parent_item_id,content,description,link_url,is_done,completed_at,position,created_at,updated_at) VALUES(?,?,?,\'\',\'\',?,?,?,?,?)');
        $ids = []; $positions = []; $insertedIds = []; $timestamp = now();
        $posQuery = $db->prepare('SELECT COALESCE(MAX(position),-1)+1 FROM checklist_items WHERE checklist_id=? AND COALESCE(parent_item_id,0)=?');
        foreach ($items as $item) {
            $depth = $item['depth'];
            $parent = $depth ? $ids[$depth-1] : null;
            if ($depth) {
                if (!array_key_exists($parent, $positions)) {
                    $posQuery->execute([$listId, $parent]);
                    $positions[$parent] = (int)$posQuery->fetchColumn();
                }
                $position = $positions[$parent]++;
            } else {
                $position = $rootPosition++;
            }
            $insert->execute([$listId,$parent,$item['content'],$item['done']?1:0,$item['done']?$timestamp:null,$position,$timestamp,$timestamp]);
            $id = (int)$db->lastInsertId();
            $ids[$depth] = $id;
            $insertedIds[] = $id;
        }
        // A parent with children takes its completion state from those children.
        for ($index = count($items)-2; $index >= 0; $index--) {
            if ($items[$index+1]['depth'] > $items[$index]['depth']) {
                recalc_checklist_item_completion($db, $insertedIds[$index], false, $listId);
            }
        }
        sync_checklist_completion($db, $listId);
        sync_checklist_applications($db, $listId);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}
