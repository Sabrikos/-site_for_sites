<?php
declare(strict_types=1);
require_once __DIR__.'/../app.php';
require_once __DIR__.'/auth.php';
requireAdmin(); // Must precede DB/config reads, including attachment responses.
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; base-uri 'none'; frame-ancestors 'none'");
if(($_SERVER['REQUEST_METHOD']??'GET')!=='GET'){http_response_code(405);header('Allow: GET');exit('Только просмотр.');}
$kind=$_GET['format']??'list';
if(!is_string($kind)||!in_array($kind,['list','html','csv'],true)){http_response_code(400);exit('Неверный формат.');}
$run=$_GET['run']??null;
if($kind!=='list' && (!is_string($run)||!preg_match('/^[a-f0-9]{32}$/D',$run))){http_response_code(400);exit('Неверный номер запуска.');}
$page=filter_var($_GET['page']??'1',FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>100000]]);
if($page===false){http_response_code(400);exit('Неверная страница.');}
$rows=[];$error='';
try{
    require_once __DIR__.'/../bd.php';
    require_once __DIR__.'/../services/DestructionAuditDocuments.php';
    $view=new DestructionAuditDocuments($pdo);
    if($kind!=='list'){
        $content=$view->document($run,$kind,dirname(__DIR__));
        header('Content-Type: '.($kind==='csv'?'text/csv':'text/html').'; charset=UTF-8');
        header('Content-Disposition: '.($kind==='csv'?'attachment':'inline').'; filename="'.$run.($kind==='csv'?'-journal.csv':'-act.html').'"');
        echo $content;exit;
    }
    $rows=$view->runs($page);
}catch(DomainException|LogicException $e){http_response_code(404);exit('Документ не сформирован: запуск отсутствует, не завершён или не содержит удалений.');}
catch(Throwable $e){http_response_code(503);$error='Просмотр недоступен. Проверьте таблицы аудита и закрытую конфигурацию реквизитов оператора.';if($kind!=='list')exit($error);}
?>
<!doctype html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Журнал уничтожения | Vega Studio</title><link rel="stylesheet" href="../styles.css"><link rel="stylesheet" href="admin.css"></head>
<body><main class="admin-shell"><?php require __DIR__.'/navigation.php'; ?><section class="admin-content">
<h1>Журнал уничтожения</h1>
<p>Только просмотр. Открытие актов и скачивание CSV не запускают очистку. Акты подтверждают только перечисленные операции в основной БД сайта.</p>
<?php if($error!==''): ?><p role="alert"><?= appEscape($error) ?></p><?php endif; ?>
<?php if($rows===[] && $error===''): ?><p>Запусков пока нет. Предварительный просмотр не создаёт записи аудита.</p><?php endif; ?>
<?php foreach($rows as $row): ?><article class="admin-card">
<h2><?= appEscape($row['run_id']) ?></h2>
<p>Начало: <?= appEscape($row['started_at']) ?> UTC. Завершение: <?= appEscape($row['finished_at']??'не завершён') ?>. Статус: <?= appEscape($row['status']) ?>. Событий: <?= (int)$row['event_count'] ?>.</p>
<?php if(in_array($row['status'],['complete','partial'],true)&&(int)$row['event_count']>0): ?>
<a href="?format=html&amp;run=<?= appEscape($row['run_id']) ?>" target="_blank" rel="noopener noreferrer">Открыть акт для печати</a>
<a href="?format=csv&amp;run=<?= appEscape($row['run_id']) ?>">Скачать журнал CSV</a>
<?php else: ?><p>Акт недоступен: запуск не завершён или подтверждённых удалений нет.</p><?php endif; ?>
</article><?php endforeach; ?>
<?php if($page>1): ?><a href="?page=<?= $page-1 ?>">Предыдущие</a><?php endif; ?>
<?php if(count($rows)===50): ?><a href="?page=<?= $page+1 ?>">Следующие</a><?php endif; ?>
</section></main></body></html>
