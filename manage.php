<?php
declare(strict_types=1);
require __DIR__.'/lib.php';
$event=pageWorkshop();
$db=db();
$lottery=isLottery($event);
$notice=takeFlash();
$session=$_SESSION['manage_booking']??null;
$currentBooking=null;
if(is_array($session)&&isset($session['id'],$session['hash'])){
    $stmt=$db->prepare('SELECT * FROM bookings WHERE id=? AND manage_hash=? LIMIT 1');
    $stmt->execute([(int)$session['id'],(string)$session['hash']]);
    $currentBooking=$stmt->fetch()?:null;
}
if($currentBooking&&isPastPurgeDate($event)){
    $db->prepare('DELETE FROM bookings WHERE id=?')->execute([$currentBooking['id']]);
    unset($_SESSION['manage_booking']);
    $currentBooking=null;
}
$slots=slotStarts($event);
$bookingRows=bookingRows();
$booked=djBySlot($bookingRows);
// The Lostopf keeps its list private (only the count is public), so the name is typed instead of picked.
$djNames=$lottery?[]:publicDjNames($event,$bookingRows);
$canManage=$currentBooking&&bookingChangeable($event,$currentBooking);
$lotteryState=null;
if($lottery&&$currentBooking){
    $now=currentTime();
    $lotto=lotterySummary($event,$bookingRows,$now);
    $status=lotteryStatus($currentBooking['slot_start'],$event,$now);
    $slotTime=$currentBooking['slot_start']!==null?formatSlot($currentBooking['slot_start']):'';
    $lotteryState=match($status){
        'pool'=>$lotto['accepting']?[tr('Im Lostopf'),tr('Chance aktuell ca. %s %% · %s offene Slots, %s auf der Liste. Der nächste Slot wird gezogen, sobald der vorherige beginnt.',$lotto['chance'],$lotto['open'],$lotto['pool'])]:[tr('Nicht gezogen'),tr('Alle Slots sind vergeben. Danke fürs Mitmachen!')],
        'next'=>[tr('Als Nächstes dran · %s Uhr',$slotTime),tr('Du wurdest gezogen. Sei rechtzeitig an den Decks.')],
        'playing'=>[tr('Jetzt an den Decks'),tr('Dein Slot läuft seit %s Uhr.',$slotTime)],
        default=>[tr('Gespielt · %s Uhr',$slotTime),tr('Danke fürs Auflegen!')],
    };
    $canWithdraw=$canManage&&!isPastPurgeDate($event);
}
?>
<!doctype html><html lang="<?=h(appLocale())?>" data-confirm-fallback="<?=th('Fortfahren?')?>"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="theme-color" content="#222"><title><?=th('Buchung verwalten ·')?> <?=h($event['title'])?></title><link rel="stylesheet" href="assets/app.css"><script defer src="assets/app.js"></script><script type="module" src="assets/manage-link.mjs"></script><script type="module" src="assets/manage-status.mjs"></script></head><body>
<main class="wrap">
<header class="topbar"><a class="brand" href="index.php"><span class="brandmark"><?=th('D')?></span><span><?=h(strtoupper($event['title']))?><small><?=th('BUCHUNG VERWALTEN')?></small></span></a><a class="admin-link" href="index.php"><?=th('ZUM WORKSHOP ↗')?></a></header>
<section class="manage-hero"><p class="eyebrow"><?=th('DEIN PERSÖNLICHER ZUGANG')?></p><h1><?=th('Buchung')?><br><em><?=th('verwalten.')?></em></h1><p><?=th($lottery?'Hier siehst du, ob du gezogen wurdest, und kannst dich abmelden, solange du noch im Lostopf bist.':'Hier kannst du deinen Slot ändern oder absagen. Änderungen sind bis zum Beginn des gebuchten Slots möglich.')?></p></section>
<?php if($notice):?><div class="notice <?=h($notice['kind'])?>" role="<?=$notice['kind']==='error'?'alert':'status'?>"><?=nl2br(h($notice['message']))?></div><?php endif;?>
<?php if(isset($_GET['invalid'])):?><div class="notice error" role="alert"><?=th('Der Link konnte nicht bestätigt werden. Er ist möglicherweise ungültig oder abgelaufen. Nutze deinen Verwaltungscode, um die Buchung zu öffnen.')?></div><?php endif;?>
<section class="panel manage-panel">
<?php if($currentBooking):?>
<div class="section-head"><div><h2><?=th($lottery?'Dein Platz im Lostopf':'Dein gebuchter Slot')?></h2><p><?=th('Du bist mit deinem persönlichen Verwaltungslink angemeldet.')?></p></div><span class="step"><?=th('ZUGANG BESTÄTIGT')?></span></div>
<?php if($lottery):?>
<?php // assets/manage-status.mjs re-fetches this page while it is open and swaps in this block when data-state changes. ?>
<div class="lottery-watch" data-lottery-watch data-state="<?=h($status.'|'.($currentBooking['slot_start']??''))?>" data-status="<?=h($status)?>" data-time="<?=h($slotTime)?>" data-next-title="<?=th('Du wurdest gezogen!')?>" data-next-body="<?=th('Du bist als Nächstes dran · %s Uhr. Sei rechtzeitig an den Decks.','%s')?>" data-playing-title="<?=th('Du bist jetzt dran!')?>" data-playing-body="<?=th('Dein Slot läuft. Ab an die Decks.')?>" data-notify-active="<?=th('Benachrichtigung aktiv')?>">
<div class="booking-summary"><strong><?=h($currentBooking['dj_name'])?></strong><span><?=h($lotteryState[0])?></span></div>
<p class="hint lottery-status" role="status"><?=h($lotteryState[1])?></p>
<?php if($canWithdraw):?><form method="post" action="index.php" class="cancel-form" data-confirm="<?=th('Wirklich aus dem Lostopf abmelden?')?>"><input type="hidden" name="action" value="cancel"><?=csrfField()?><button class="text-button danger" type="submit"><?=th('Aus dem Lostopf abmelden')?></button></form><?php endif;?>
<?php if($status==='pool'&&$lotto['accepting']):?><p class="notify-line" data-notify hidden><button type="button" class="button secondary" data-notify-button><?=th('Benachrichtigen, wenn ich gezogen werde')?></button><span class="hint" data-notify-hint><?=th('Diese Seite prüft alle 30 Sekunden, ob du gezogen wurdest. Die Benachrichtigung kommt, solange sie in einem Tab geöffnet bleibt.')?></span></p><?php endif;?>
</div>
<?php else:?>
<div class="booking-summary"><strong><?=h($currentBooking['dj_name'])?></strong><span><?=h(displayDate(substr($currentBooking['slot_start'],0,10)))?> <?=th('·')?> <?=h(formatSlot($currentBooking['slot_start']))?> <?=th('Uhr')?></span></div>
<p class="calendar-line"><a class="manage-link" href="<?=h(calendarUrl($currentBooking['slot_start']))?>"><?=th('In den Kalender eintragen ↓')?></a><span class="hint"><?=th('Mit Erinnerung zwei Stunden vorher. Nach einer Slot-Änderung neu eintragen.')?></span></p>
<?php if($canManage):?>
<form method="post" action="index.php" class="inline-form"><input type="hidden" name="action" value="move"><?=csrfField()?><label for="slot_change"><?=th('Neuen freien Slot wählen')?></label><select name="slot_start" id="slot_change" required><?php foreach($slots as $slot):if(isset($booked[$slot])&&$slot!==$currentBooking['slot_start'])continue;if(new DateTimeImmutable($slot,appTimezone())<=currentTime())continue;?><option value="<?=h($slot)?>" <?=$slot===$currentBooking['slot_start']?'selected':''?>><?=h(displayDate(substr($slot,0,10)))?> <?=th('·')?> <?=h(formatSlot($slot))?> <?=th('Uhr')?></option><?php endforeach;?></select><button class="button secondary" type="submit"><?=th('Slot ändern')?></button></form>
<form method="post" action="index.php" class="cancel-form" data-confirm="<?=th('Buchung wirklich absagen?')?>"><input type="hidden" name="action" value="cancel"><?=csrfField()?><button class="text-button danger" type="submit"><?=th('Buchung absagen')?></button></form>
<?php else:?><p class="hint"><?=th('Änderungen sind nur bis zum Beginn des gebuchten Slots möglich.')?></p><?php endif;?>
<?php endif;?>
<?php else:?>
<div class="section-head"><div><h2><?=th('Mit Verwaltungscode öffnen')?></h2><p><?=th('Gib den DJ-Namen und den Code ein, der dir nach der Buchung angezeigt wurde.')?></p></div><span class="step"><?=th('VERWALTEN')?></span></div>
<form method="post" action="index.php" class="form-grid"><input type="hidden" name="action" value="lookup"><?=csrfField()?>
<div class="field"><label for="lookup_name"><?=th('DJ-Name')?></label><?php if($lottery):?><input id="lookup_name" name="dj_name" maxlength="32" autocomplete="nickname" required><?php else:?><select id="lookup_name" name="dj_name" required><option value=""><?=th('DJ auswählen')?></option><?php foreach($djNames as $djName):?><option value="<?=h($djName)?>"><?=h($djName)?></option><?php endforeach;?></select><?php endif;?></div>
<div class="field"><label for="manage_code"><?=th('Verwaltungscode')?></label><input id="manage_code" name="manage_code" autocomplete="one-time-code" required></div>
<div class="full form-actions"><span class="hint"><?=th('Der Code gibt Zugriff auf die Buchung. Teile ihn nicht weiter.')?></span><button class="button secondary" type="submit"><?=th('Buchung öffnen')?></button></div></form>
<?php endif;?>
</section>
<footer class="footer"><a href="privacy.php"><?=th('Datenschutzhinweis')?></a><span><?=th('DJ WORKSHOP · DATENARM ENTWORFEN')?></span><a href="index.php"><?=th('Zur Anmeldung')?></a></footer>
</main></body></html>
