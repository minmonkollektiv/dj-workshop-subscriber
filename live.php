<?php
declare(strict_types=1);
require __DIR__.'/lib.php';
// Public projector view: current and next DJ slots, computed from the server clock.
$event=workshop();
$now=currentTime();
$djBySlot=array_column(db()->query('SELECT dj_name,slot_start FROM bookings')->fetchAll(),'dj_name','slot_start');
$board=slotBoard($event,$djBySlot,$now);
$tz=(string)($config['timezone']??'Europe/Berlin');
// The client clock only ticks between refreshes; it is re-synced to the server time on every refresh.
$countdownTo=$board['countdown_to'];
$showCountdown=$countdownTo&&$countdownTo->getTimestamp()-$now->getTimestamp()<=86400;
function liveDj(?array $slot):string{return $slot&&$slot['dj']!==null?h($slot['dj']):'<span class="live-open">Offener Slot</span>';}
function liveTime(array $slot):string{return h($slot['start']->format('H:i')).'–'.h($slot['end']->format('H:i'));}
?>
<!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><meta name="theme-color" content="#101210"><title>Live · <?=h($event['title'])?></title><link rel="stylesheet" href="assets/app.css"><noscript><meta http-equiv="refresh" content="30"></noscript><script type="module" src="assets/live.mjs"></script></head><body class="live-body">
<main class="live">
<header class="live-top"><div class="live-title"><span class="brandmark">D</span><div><h2><?=h($event['title'])?></h2><small>LIVE AN DEN DECKS</small></div></div><span class="live-clock" id="live-clock" data-tz="<?=h($tz)?>"><?=h($now->format('H:i:s'))?></span></header>
<section id="live-board" class="live-board live-<?=h($board['state'])?>" data-now="<?=h((string)($now->getTimestamp()*1000))?>"<?php if($showCountdown):?> data-countdown-to="<?=h((string)($countdownTo->getTimestamp()*1000))?>"<?php endif;?>>
<?php if($board['state']==='after'):?>
<div class="live-now"><p class="eyebrow">WORKSHOP BEENDET</p><h1>Danke fürs Auflegen.</h1></div>
<?php else:?>
<div class="live-now">
<?php if($board['state']==='running'):?>
<p class="eyebrow">JETZT AN DEN DECKS</p><h1><?=liveDj($board['current'])?></h1><p class="live-meta"><?=liveTime($board['current'])?> Uhr<?php if($showCountdown):?> · noch <span data-countdown><?=h(formatRemaining($countdownTo->getTimestamp()-$now->getTimestamp()))?></span><?php endif;?></p>
<?php elseif($board['state']==='break'):?>
<p class="eyebrow">KURZE PAUSE</p><h1>Gleich geht’s weiter.</h1><p class="live-meta">Nächster Slot <?=h($board['next']['start']->format('H:i'))?> Uhr<?php if($showCountdown):?> · in <span data-countdown><?=h(formatRemaining($countdownTo->getTimestamp()-$now->getTimestamp()))?></span><?php endif;?></p>
<?php else:?>
<p class="eyebrow"><?=h(strtoupper(displayDate($event['workshop_date'])))?></p><h1>Gleich geht’s los.</h1><p class="live-meta">Start <?=h($board['first_start']->format('H:i'))?> Uhr<?php if($showCountdown):?> · in <span data-countdown><?=h(formatRemaining($countdownTo->getTimestamp()-$now->getTimestamp()))?></span><?php endif;?></p>
<?php endif;?>
</div>
<?php if($board['next']):?>
<div class="live-next"><p class="eyebrow">ALS NÄCHSTES</p><h2><?=liveDj($board['next'])?></h2><p class="live-meta"><?=liveTime($board['next'])?> Uhr</p></div>
<?php else:?>
<div class="live-next"><p class="eyebrow">DANACH</p><h2>Ende des Workshops</h2><p class="live-meta"><?=h($board['event_end']->format('H:i'))?> Uhr</p></div>
<?php endif;?>
<?php if($board['later']):?>
<ol class="live-later"><?php foreach($board['later'] as $slot):?><li><span><?=h($slot['start']->format('H:i'))?></span><?=liveDj($slot)?></li><?php endforeach;?></ol>
<?php endif;?>
<?php endif;?>
</section>
</main></body></html>
