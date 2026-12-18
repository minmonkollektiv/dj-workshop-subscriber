<?php
declare(strict_types=1);
const DJWS_NO_SESSION=true; // public read-only page, polled every 15 s: no session or cookie needed
require __DIR__.'/lib.php';
// The live view may use the microphone for its visuals (analysed locally only); every other page keeps it blocked.
header('Permissions-Policy: camera=(), microphone=(self), geolocation=()');
// Public projector view: current and next DJ slots, computed from the server clock.
$now=currentTime();
$event=pageWorkshop($now);
$lottery=isLottery($event);
$bookingRows=bookingRows();
$djBySlot=djNamesVisible($event)?djBySlot($bookingRows):[];
// Lostopf: later slots are not known yet, so the board shows how many DJs are still in the pool instead.
$poolSize=$lottery?count(lotteryPoolNames($bookingRows)):0;
$board=slotBoard($event,$djBySlot,$now);
$visuals=liveVisualSettings($config);
// The client clock only ticks between refreshes; it is re-synced to the server time on every refresh.
$countdownTo=$board['countdown_to'];
$remaining=$countdownTo?$countdownTo->getTimestamp()-$now->getTimestamp():null;
$showCountdown=$remaining!==null&&$remaining<=86400;
// $template is translated HTML with one %s for the ticking countdown.
$countdown=fn(string $template):string=>$showCountdown?' · '.sprintf($template,'<span data-countdown>'.h(formatRemaining($remaining)).'</span>'):'';
function liveDj(?array $slot,bool $drawPending=false):string{return $slot&&$slot['dj']!==null?h($slot['dj']):'<span class="live-open">'.th($drawPending?'Wird ausgelost':'Offener Slot').'</span>';}
function liveTime(array $slot):string{return h($slot['start']->format('H:i')).'–'.h($slot['end']->format('H:i'));}
?>
<!doctype html><html lang="<?=h(appLocale())?>" data-confirm-fallback="<?=th('Fortfahren?')?>"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><meta name="theme-color" content="#101210"><title><?=th('Live · %s',$event['title'])?></title><link rel="stylesheet" href="assets/app.css"><noscript><meta http-equiv="refresh" content="30"></noscript><script type="module" src="assets/live.mjs"></script></head><body class="live-body">
<canvas id="live-visuals" class="live-visuals" aria-hidden="true" hidden></canvas>
<main class="live">
<header class="live-top"><div class="live-title"><span class="brandmark">D</span><div><h2><?=h($event['title'])?></h2><small><?=th('LIVE AN DEN DECKS')?></small></div></div><span class="live-clock" id="live-clock" data-tz="<?=h(appTimezone()->getName())?>"><?=h($now->format('H:i:s'))?></span></header>
<section id="live-board" class="live-board live-<?=h($board['state'])?>" data-visuals="<?=$visuals['enabled']?'1':'0'?>" data-visual-style="<?=h($visuals['style'])?>" data-visual-rotate="<?=$visuals['rotate']?'1':'0'?>" data-mic="<?=$visuals['mic']?'1':'0'?>" data-mic-gain="<?=h((string)($visuals['mic_gain']/100))?>" data-now="<?=h((string)($now->getTimestamp()*1000))?>"<?php if($showCountdown):?> data-countdown-to="<?=h((string)($countdownTo->getTimestamp()*1000))?>"<?php endif;?>>
<?php if($board['state']==='after'):?>
<div class="live-now"><p class="eyebrow"><?=th('WORKSHOP BEENDET')?></p><h1><?=th('Danke fürs Auflegen.')?></h1></div>
<?php if($board['later']):?><div class="live-lineup"><p class="eyebrow"><?=th('LINE-UP')?></p><ol class="live-later"><?php foreach($board['later'] as $slot):?><li><span><?=h($slot['start']->format('H:i'))?></span><?=liveDj($slot)?></li><?php endforeach;?></ol></div><?php endif;?>
<?php else:?>
<div class="live-now">
<?php if($board['state']==='running'):?>
<p class="eyebrow"><?=th('JETZT AN DEN DECKS')?></p><h1><?=liveDj($board['current'])?></h1><p class="live-meta"><?=thHtml('%s Uhr',liveTime($board['current']))?><?=$countdown(th('noch %s'))?></p>
<?php elseif($board['state']==='break'):?>
<p class="eyebrow"><?=th('KURZE PAUSE')?></p><h1><?=th('Gleich geht’s weiter.')?></h1><p class="live-meta"><?=th('Nächster Slot %s Uhr',$board['next']['start']->format('H:i'))?><?=$countdown(th('in %s'))?></p>
<?php else:?>
<p class="eyebrow"><?=h(strtoupper(displayDate($event['workshop_date'])))?></p><h1><?=th('Gleich geht’s los.')?></h1><p class="live-meta"><?=th('Start %s Uhr',$board['next']['start']->format('H:i'))?><?=$countdown(th('in %s'))?></p>
<?php endif;?>
</div>
<?php if($board['next']):?>
<div class="live-next" data-fresh-label="<?=th('FRISCH GEZOGEN')?>"<?php if($lottery):?> data-draw-slot="<?=h($board['next']['start']->format('Y-m-d H:i'))?>" data-draw-dj="<?=h((string)($board['next']['dj']??''))?>"<?php endif;?>><p class="eyebrow"><?=th('ALS NÄCHSTES')?></p><h2><?=liveDj($board['next'],$lottery&&$poolSize>0)?></h2><p class="live-meta"><?=thHtml('%s Uhr',liveTime($board['next']))?></p></div>
<?php else:?>
<div class="live-next"><p class="eyebrow"><?=th('DANACH')?></p><h2><?=th('Ende des Workshops')?></h2><p class="live-meta"><?=th('%s Uhr',$board['current']['end']->format('H:i'))?></p></div>
<?php endif;?>
<?php if($lottery):?>
<p class="live-pool"><?=th($poolSize===1?'Noch 1 DJ im Lostopf':'Noch %s DJs im Lostopf',(string)$poolSize)?></p>
<?php elseif($board['later']):?>
<ol class="live-later"><?php foreach($board['later'] as $slot):?><li><span><?=h($slot['start']->format('H:i'))?></span><?=liveDj($slot)?></li><?php endforeach;?></ol>
<?php endif;?>
<?php endif;?>
</section>
<button id="live-fullscreen" class="live-fullscreen" type="button" data-fullscreen-enter="<?=th('Vollbild')?>" data-fullscreen-exit="<?=th('Vollbild beenden')?>" hidden><?=th('Vollbild')?></button>
<p id="live-visuals-hint" class="live-hint" hidden><?=th('Klicken oder eine Taste drücken, um das Mikrofon für die Visuals zu aktivieren.')?></p>
</main></body></html>
