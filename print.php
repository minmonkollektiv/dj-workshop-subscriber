<?php
declare(strict_types=1);
require __DIR__.'/lib.php';
requireAdmin();
// Printable running order for the decks: every slot with its DJ and room for notes. Admin only, as it lists DJ names.
$event=workshop();
tryLotteryDraw($event);
$lottery=isLottery($event);
$djBySlot=array_column(db()->query('SELECT dj_name,slot_start FROM bookings WHERE slot_start IS NOT NULL')->fetchAll(),'dj_name','slot_start');
// Lostopf: slots not drawn yet stay blank to fill in by hand; the remaining pool is printed as a checklist.
$pool=$lottery?db()->query('SELECT dj_name FROM bookings WHERE slot_start IS NULL ORDER BY dj_name')->fetchAll(PDO::FETCH_COLUMN):[];
$duration=(int)$event['duration_minutes'];
$slots=slotStarts($event);
$bookedCount=count(array_intersect_key($djBySlot,array_flip($slots)));
?>
<!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>Ablaufplan · <?=h($event['title'])?></title><link rel="stylesheet" href="assets/app.css"><script defer src="assets/app.js"></script></head><body class="print-body">
<main class="print-sheet">
<div class="print-actions"><a class="button secondary" href="admin.php?view=day#bookings">← Zurück zum Admin</a><button class="button" type="button" data-print>Drucken</button></div>
<header class="print-head"><p class="print-eyebrow">ABLAUFPLAN · <?=h((string)$bookedCount)?> / <?=h((string)count($slots))?> SLOTS <?=$lottery?'GEZOGEN':'GEBUCHT'?></p><h1><?=h($event['title'])?></h1><p><?=h(displayDate($event['workshop_date']))?><?php if($event['venue']):?> · <?=h($event['venue'])?><?php endif;?> · je <?=h((string)$duration)?> Min.<?php if((int)$event['break_minutes']>0):?>, <?=h((string)$event['break_minutes'])?> Min. Pause<?php endif;?></p></header>
<table class="print-table"><thead><tr><th scope="col">Zeit</th><th scope="col">DJ</th><th scope="col">Notizen</th></tr></thead><tbody>
<?php foreach($slots as $slot):$dj=$djBySlot[$slot]??null;?>
<tr<?=$dj===null?' class="is-open"':''?>><td class="print-time"><?=h(formatSlot($slot))?>–<?=h((new DateTimeImmutable($slot,appTimezone()))->modify('+'.$duration.' minutes')->format('H:i'))?></td><td><?=$dj===null?($lottery?'':'offen'):h($dj)?></td><td></td></tr>
<?php endforeach;?>
</tbody></table>
<?php if($lottery):?><section class="print-pool"><p class="print-eyebrow">IM LOSTOPF · <?=h((string)count($pool))?> DJS</p><?php if($pool):?><ul><?php foreach($pool as $name):?><li><span class="print-check"></span><?=h($name)?></li><?php endforeach;?></ul><?php else:?><p class="print-foot">Der Lostopf ist leer.</p><?php endif;?></section><?php endif;?>
<p class="print-foot">Enthält DJ-Namen. Bitte nach dem Workshop entsorgen. · Stand <?=h(currentTime()->format('d.m.Y H:i'))?> Uhr</p>
</main></body></html>
