<?php
declare(strict_types=1);
require __DIR__.'/lib.php';
requireAdmin();
// Printable running order for the decks: every slot with its DJ and room for notes. Admin only, as it lists DJ names.
$event=pageWorkshop();
$lottery=isLottery($event);
$bookingRows=bookingRows();
$djBySlot=djBySlot($bookingRows);
// Lostopf: slots not drawn yet stay blank to fill in by hand; the remaining pool is printed as a checklist.
$pool=$lottery?lotteryPoolNames($bookingRows):[];
$duration=(int)$event['duration_minutes'];
$slots=slotStarts($event);
$bookedCount=count(array_intersect_key($djBySlot,array_flip($slots)));
?>
<!doctype html><html lang="<?=h(appLocale())?>" data-confirm-fallback="<?=th('Fortfahren?')?>"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title><?=th('Ablaufplan ·')?> <?=h($event['title'])?></title><link rel="stylesheet" href="assets/app.css"><script defer src="assets/app.js"></script></head><body class="print-body">
<main class="print-sheet">
<div class="print-actions"><a class="button secondary" href="admin.php?view=day#bookings"><?=th('← Zurück zum Admin')?></a><button class="button" type="button" data-print><?=th('Drucken')?></button></div>
<header class="print-head"><p class="print-eyebrow"><?=th('ABLAUFPLAN ·')?> <?=h((string)$bookedCount)?> <?=th('/')?> <?=h((string)count($slots))?> <?=th('SLOTS')?> <?=th($lottery?'GEZOGEN':'GEBUCHT')?></p><h1><?=h($event['title'])?></h1><p><?=h(displayDate($event['workshop_date']))?><?php if($event['venue']):?> <?=th('·')?> <?=h($event['venue'])?><?php endif;?> <?=th('· je')?> <?=h((string)$duration)?> <?=th('Min.')?><?php if((int)$event['break_minutes']>0):?><?=th(',')?> <?=h((string)$event['break_minutes'])?> <?=th('Min. Pause')?><?php endif;?></p></header>
<table class="print-table"><thead><tr><th scope="col"><?=th('Zeit')?></th><th scope="col"><?=th('DJ')?></th><th scope="col"><?=th('Notizen')?></th></tr></thead><tbody>
<?php foreach($slots as $slot):$dj=$djBySlot[$slot]??null;?>
<tr<?=$dj===null?' class="is-open"':''?>><td class="print-time"><?=h(formatSlot($slot))?><?=th('–')?><?=h(slotEnd($slot,$event)->format('H:i'))?></td><td><?=$dj===null?($lottery?'':th('offen')):h($dj)?></td><td></td></tr>
<?php endforeach;?>
</tbody></table>
<?php if($lottery):?><section class="print-pool"><p class="print-eyebrow"><?=th('IM LOSTOPF ·')?> <?=h((string)count($pool))?> <?=th('DJS')?></p><?php if($pool):?><ul><?php foreach($pool as $name):?><li><span class="print-check"></span><?=h($name)?></li><?php endforeach;?></ul><?php else:?><p class="print-foot"><?=th('Der Lostopf ist leer.')?></p><?php endif;?></section><?php endif;?>
<p class="print-foot"><?=th('Enthält DJ-Namen. Bitte nach dem Workshop entsorgen. · Stand')?> <?=h(currentTime()->format('d.m.Y H:i'))?> <?=th('Uhr')?></p>
</main></body></html>
