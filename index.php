<?php
declare(strict_types=1);
require __DIR__.'/lib.php';

$event=pageWorkshop();
$db=db();
$lottery=isLottery($event);
$notice=takeFlash();
if($_SERVER['REQUEST_METHOD']==='POST'){
    $action=(string)($_POST['action']??'');
    if($action==='redeem'){
        $token=(string)($_POST['token']??'');
        $booking=$token!==''?tokenFromHash(tokenHash($token)):null;
        if($booking&&!isPastPurgeDate($event)){
            session_regenerate_id(true);
            $_SESSION['manage_booking']=['id'=>(int)$booking['id'],'hash'=>$booking['manage_hash']];
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok'=>true]);exit;
        }
        http_response_code(400);header('Content-Type: application/json; charset=utf-8');echo json_encode(['ok'=>false]);exit;
    }
    if($action==='lookup'){
        requireCsrf();
        $name=trim((string)($_POST['dj_name']??''));$token=trim((string)($_POST['manage_code']??''));
        $booking=$token!==''?tokenFromHash(tokenHash($token)):null;
        if($booking&&hash_equals((string)$booking['dj_name_norm'],djNameNorm($name))&&!isPastPurgeDate($event)){
            session_regenerate_id(true);$_SESSION['manage_booking']=['id'=>(int)$booking['id'],'hash'=>$booking['manage_hash']];
            flash('ok','Buchung gefunden.');redirectTo('manage.php');
        }
        flash('error','Keine passende Buchung gefunden. Prüfe DJ-Name und Verwaltungscode.');redirectTo('manage.php');
    }
    if(in_array($action,['move','cancel'],true)){
        requireCsrf();
        $manageSession=$_SESSION['manage_booking']??null;
        $s=$db->prepare('SELECT * FROM bookings WHERE id=? AND manage_hash=? LIMIT 1');
        $s->execute([(int)($manageSession['id']??0),(string)($manageSession['hash']??'')]);
        $booking=$s->fetch();
        if(!$booking){flash('error','Bitte melde dich erneut mit deinem Verwaltungscode oder Magic Link an.');unset($_SESSION['manage_booking']);redirectTo('manage.php');}
        if($lottery){
            // Lostopf: no slot choice; withdrawing is possible only until the DJ has been drawn.
            if($action==='move'){flash('error','Im Lostopf wird die Reihenfolge gezogen; eine Slot-Wahl gibt es nicht.');redirectTo('manage.php');}
            $q=$db->prepare('DELETE FROM bookings WHERE id=? AND slot_start IS NULL');$q->execute([$booking['id']]);
            if($q->rowCount()!==1){flash('error','Du wurdest bereits gezogen. Wende dich bei Fragen direkt an das Workshop-Team.');redirectTo('manage.php');}
            unset($_SESSION['manage_booking']);flash('ok','Du hast dich aus dem Lostopf abgemeldet.');redirectTo('index.php');
        }
        if(!bookingChangeable($event,$booking)){flash('error','Änderungen sind nur bis zum Beginn des gebuchten Slots möglich.');redirectTo('manage.php');}
        if($action==='cancel'){
            $db->prepare('DELETE FROM bookings WHERE id=?')->execute([$booking['id']]);
            unset($_SESSION['manage_booking']);flash('ok','Deine Buchung wurde abgesagt.');redirectTo('index.php');
        }
        $target=(string)($_POST['slot_start']??'');
        if(!in_array($target,slotStarts($event),true)||new DateTimeImmutable($target,appTimezone())<=currentTime()){
            flash('error','Dieser Slot ist nicht verfuegbar.');redirectTo('manage.php');
        }
        try{
            $db->beginTransaction();$lockedEvent=$db->query('SELECT * FROM workshop WHERE id=1 FOR UPDATE')->fetch();
            if(!$lockedEvent||!in_array($target,slotStarts($lockedEvent),true)||new DateTimeImmutable($target,appTimezone())<=currentTime())throw new RuntimeException('Slot nicht mehr verfuegbar.');
            $q=$db->prepare('UPDATE bookings SET slot_start=? WHERE id=?');$q->execute([$target,$booking['id']]);
            $db->commit();flash('ok','Dein Slot wurde geaendert.');
        }catch(Throwable $e){if($db->inTransaction())$db->rollBack();flash('error','Der Slot ist inzwischen belegt. Bitte wähle einen anderen.');}
        redirectTo('manage.php');
    }
    if($action==='book'){
        requireCsrf();
        $name=trim((string)($_POST['dj_name']??''));$email=trim((string)($_POST['email']??''));$target=(string)($_POST['slot_start']??'');
        if(!validDjName($name)){flash('error','Der DJ-Name muss 2 bis 32 Zeichen lang sein; erlaubt sind Buchstaben, Zahlen, Leerzeichen und . _ - .');redirectTo('index.php#signup');}
        if($email!==''&&!filter_var($email,FILTER_VALIDATE_EMAIL)){flash('error','Bitte prüfe die optionale E-Mail-Adresse.');redirectTo('index.php#signup');}
        if($lottery)$target=null;
        elseif(!in_array($target,slotStarts($event),true)||new DateTimeImmutable($target,appTimezone())<=currentTime()){flash('error','Bitte wähle einen freien Slot in der Zukunft.');redirectTo('index.php#signup');}
        $token=randomToken();$success=false;$closed=false;
        try{
            $db->beginTransaction();$locked=$db->query('SELECT * FROM workshop WHERE id=1 FOR UPDATE')->fetch();
            if(!$locked||isLottery(withWorkshopDefaults($locked))!==$lottery)throw new RuntimeException('Modus geaendert.');
            if($lottery){
                // Applications stay open until the last slot's DJ has been drawn.
                if(!lotterySummary($event,$db->query('SELECT slot_start FROM bookings')->fetchAll(),currentTime())['accepting']){$closed=true;throw new RuntimeException('Lostopf geschlossen.');}
            }elseif(!in_array($target,slotStarts($locked),true))throw new RuntimeException('Slotplan geaendert.');
            $stmt=$db->prepare('INSERT INTO bookings(workshop_id,dj_name,dj_name_norm,slot_start,manage_hash,created_at) VALUES(1,?,?,?,?,NOW())');
            $stmt->execute([$name,djNameNorm($name),$target,tokenHash($token)]);$db->commit();$success=true;
        }catch(Throwable $e){if($db->inTransaction())$db->rollBack();}
        if($closed){flash('error','Die Anmeldung für diesen Workshop ist geschlossen: Alle Slots sind bereits gezogen.');redirectTo('index.php#signup');}
        if(!$success){flash('error',tr($lottery?'Dieser DJ-Name ist bereits im Lostopf. Bitte wähle einen anderen Namen.':'Dieser DJ-Name oder Slot ist bereits vergeben. Bitte wähle einen anderen Slot oder Namen.'));redirectTo('index.php#signup');}
        if($lottery){
            $date=displayDate($event['workshop_date']);
            if($email!==''&&sendBookingMail($email,manageUrl($token),false,['title'=>$event['title'],'lottery'=>true,'date'=>$event['workshop_date']]))flash('ok',tr('Du bist im Lostopf für den %s. Der persönliche Verwaltungslink wurde an die angegebene Adresse gesendet.',$date));
            elseif($email!=='')flash('warn',tr('Du bist im Lostopf für den %s, aber der E-Mail-Versand ist fehlgeschlagen. Dein Zugangscode wird einmal hier angezeigt: %s',$date,$token));
            else flash('secret',tr('Du bist im Lostopf für den %s. Bewahre diesen Verwaltungscode sicher auf; er wird nicht erneut angezeigt. Damit siehst du, wann du dran bist: %s',$date,$token));
            redirectTo('index.php#signup');
        }
        if($email!==''){
            if(sendBookingMail($email,manageUrl($token),false,['title'=>$event['title'],'slot'=>$target])){flash('ok',tr('Dein Platz für %s um %s Uhr ist reserviert. Der persönliche Verwaltungslink wurde an die angegebene Adresse gesendet.',displayDate(substr($target,0,10)),formatSlot($target)),['calendar'=>$target]);}
            else{flash('warn',tr('Dein Platz für %s um %s Uhr ist reserviert, aber der E-Mail-Versand ist fehlgeschlagen. Dein Zugangscode wird einmal hier angezeigt: %s',displayDate(substr($target,0,10)),formatSlot($target),$token),['calendar'=>$target]);}
        }else{flash('secret',tr('Dein Platz für %s um %s Uhr ist reserviert. Bewahre diesen Verwaltungscode sicher auf; er wird nicht erneut angezeigt: %s',displayDate(substr($target,0,10)),formatSlot($target),$token),['calendar'=>$target]);}
        redirectTo('index.php#signup');
    }
}
$event=workshop();
$slots=slotStarts($event);
$bookingRows=bookingRows();
$booked=djBySlot($bookingRows);
$freeCount=0;foreach($slots as $slot)if(!isset($booked[$slot])&&new DateTimeImmutable($slot,appTimezone())>currentTime())$freeCount++;
$canSignup=signupOpen($event)&&!isPastPurgeDate($event);
if($lottery){
    // Lostopf: the public page shows only how many are on the list, never their names.
    $lotto=lotterySummary($event,$bookingRows,currentTime());
    $canSignup=$lotto['accepting']&&!isPastPurgeDate($event);
    $joinChance=lotteryChance($lotto['open'],$lotto['pool']+1); // chance for someone joining now
}
$percent=count($slots)?(int)(floor(100*($freeCount/count($slots))/10)*10):0;
$eventEnd=eventEnd($event)->format('H:i');
?>
<!doctype html><html lang="<?=h(appLocale())?>" data-confirm-fallback="<?=th('Fortfahren?')?>"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="theme-color" content="#101210"><title><?=h($event['title'])?></title><link rel="stylesheet" href="assets/app.css"><script defer src="assets/app.js"></script><script type="module" src="assets/manage-link.mjs"></script></head><body>
<main class="wrap">
<header class="topbar"><a class="brand" href="index.php"><span class="brandmark"><?=th('D')?></span><span><?=h(strtoupper($event['title']))?><small><?=th('DJ WORKSHOP · OPEN DECKS')?></small></span></a><a class="admin-link" href="https://www.minmon.de" target="_blank" rel="noopener noreferrer"><?=th('MINMON KOLLEKTIV ↗')?></a></header>
<section class="hero"><div><p class="eyebrow"><?=th('Vinyl · Plattenspieler · gemeinsames Auflegen')?></p><h1><?=h($event['claim']?:tr('Just Vinyl.'))?></h1><div class="eventline"><div class="eventbit"><b><?=h(strtoupper(displayDate($event['workshop_date'])))?></b><small><?=th('Nächster Workshop')?></small></div><div class="eventbit"><b><?php if($event['venue_site_url']):?><a class="venue-link" href="<?=h($event['venue_site_url'])?>" target="_blank" rel="noopener noreferrer"><?=h($event['venue']?:tr('Ort ansehen'))?></a><?php else:?><?=h($event['venue']?:tr('Ort folgt'))?><?php endif;?></b><small><?=th('Workshop-Ort')?></small></div></div></div><p class="hero-copy"><?=nl2br(h($event['description']?:tr('Ein offener Einstieg ins Auflegen: Gemeinsam lernen wir, Lieblingsplatten am Mixer zu verbinden. Bring ein paar Vinyls mit; Vorkenntnisse brauchst du nicht. Du kannst auch einfach zuhören, zuschauen und mit anderen über Musik sprechen.')))?></p></section>
<?php if($notice):?><div class="notice <?=h($notice['kind'])?>" role="<?=$notice['kind']==='error'?'alert':'status'?>"><?=nl2br(h($notice['message']))?><?php if(!empty($notice['calendar'])):?><a class="notice-link" href="<?=h(calendarUrl((string)$notice['calendar']))?>"><?=th('In den Kalender eintragen ↓')?></a><?php endif;?></div><?php endif;?>
<section class="content">
<div>
<div class="panel" id="signup">
<?php if($lottery):?>
<div class="section-head"><div><h2><?=th('Komm in den Lostopf')?></h2><p><?=th('Die Reihenfolge wird am Workshoptag zufällig gezogen ·')?> <?=h((string)$event['duration_minutes'])?> <?=th('Minuten je Slot')?></p></div><span class="step"><?=th('LOSTOPF')?></span></div>
<?php if(!$canSignup):?><div class="notice"><?=th('Die Anmeldung für diesen Workshop ist geschlossen.')?></div><?php else:?>
<p class="lottery-odds"><strong><?=h((string)$lotto['open'])?> <?=th($lotto['open']===1?'Slot':'Slots')?></strong> <?=th('·')?> <strong><?=h((string)$lotto['pool'])?></strong> <?=th('auf der Liste · Chance aktuell ca.')?> <strong><?=h((string)$joinChance)?> <?=th('%')?></strong></p>
<p class="hint"><?=th('Jeder Slot wird zufällig aus dem Lostopf gezogen, kurz bevor der vorherige Slot beginnt. Wenn mehr DJs auf der Liste stehen als Slots frei sind, kommen nicht alle dran. Weitere Anmeldungen senken die Chance.')?></p>
<form method="post" class="booking-form"><input type="hidden" name="action" value="book"><?=csrfField()?>
<div class="form-grid">
<div class="field"><label for="dj_name"><?=th('DJ-Name')?></label><input id="dj_name" name="dj_name" maxlength="32" autocomplete="nickname" required placeholder="<?=th('z. B. sideA')?>"></div>
<div class="field"><label for="email"><?=th('E-Mail für den Verwaltungslink')?> <small><?=th('(optional)')?></small></label><input id="email" name="email" type="email" autocomplete="email" placeholder="<?=th('name@example.org')?>"><span class="hint"><?=th('Die Adresse wird nach dem Versand nicht in der App gespeichert. Ohne E-Mail wird dein Verwaltungscode einmal angezeigt.')?></span></div>
<div class="full form-actions"><span class="hint"><?=th('Deine Angaben werden gemäß')?> <a href="privacy.php"><?=th('Datenschutzhinweis')?></a> <?=th('verarbeitet.')?></span><button class="button" type="submit"><?=th('In den Lostopf ↗')?></button></div>
</div></form>
<?php endif;?>
<?php else:?>
<div class="section-head"><div><h2><?=th('Reservier deinen Platz')?></h2><p><?=th('Ein Slot pro DJ-Name ·')?><?=h((string)$event['duration_minutes'])?> <?=th('Minuten je Slot')?></p></div><span class="step"><?=th('01 / 02')?></span></div>
<?php if(!$canSignup):?><div class="notice"><?=th('Die Anmeldung für diesen Workshop ist geschlossen.')?></div><?php elseif($freeCount===0):?><div class="notice"><?=th('Alle Plaetze sind belegt. Eine Warteliste gibt es für diesen Workshop nicht.')?></div><?php else:?>
<form method="post" class="booking-form"><input type="hidden" name="action" value="book"><?=csrfField()?>
<div class="slots">
<?php foreach($slots as $i=>$slot):$isBooked=isset($booked[$slot])||new DateTimeImmutable($slot,appTimezone())<=currentTime();?>
<label class="slot <?= $isBooked?'is-full':'' ?>"><input type="radio" name="slot_start" value="<?=h($slot)?>" required <?= $isBooked?'disabled':'' ?>><span class="slot-time"><?=h(formatSlot($slot))?></span><span class="slot-state"><?=$isBooked?th('Belegt'):h((string)$event['duration_minutes']).' '.th('Min.')?></span></label>
<?php endforeach;?>
</div>
<div class="form-grid">
<div class="field"><label for="dj_name"><?=th('DJ-Name')?></label><input id="dj_name" name="dj_name" maxlength="32" autocomplete="nickname" required placeholder="<?=th('z. B. sideA')?>"></div>
<div class="field"><label for="email"><?=th('E-Mail für den Verwaltungslink')?> <small><?=th('(optional)')?></small></label><input id="email" name="email" type="email" autocomplete="email" placeholder="<?=th('name@example.org')?>"><span class="hint"><?=th('Die Adresse wird nach dem Versand nicht in der App gespeichert. Ohne E-Mail wird dein Verwaltungscode einmal angezeigt.')?></span></div>
<div class="full form-actions"><span class="hint"><?=th('Deine Angaben werden gemaess')?> <a href="privacy.php"><?=th('Datenschutzhinweis')?></a> <?=th('verarbeitet.')?></span><button class="button" type="submit"><?=th('Slot reservieren ↗')?></button></div>
</div></form>
<?php endif;?>
<?php endif;?>
</div>
</div>
<aside class="panel summary"><p class="eyebrow"><?=th('NAECHSTER TERMIN')?></p><h2><?=h(displayDate($event['workshop_date']))?></h2><p><?=h(formatSlot($slots[0]))?><?=th('–')?><?=h(formatSlot(end($slots)))?> <?=th('·')?> <?php if($event['venue_site_url']):?><a class="venue-link" href="<?=h($event['venue_site_url'])?>" target="_blank" rel="noopener noreferrer"><?=h($event['venue']?:'Ort ansehen')?></a><?php else:?><?=h($event['venue']?:'Ort folgt')?><?php endif;?></p><?php if($event['venue_url']):?><a class="map-link" href="<?=h($event['venue_url'])?>" target="_blank" rel="noopener noreferrer"><?=th('Karte ansehen ↗')?></a><?php endif;?><div class="rule"></div><?php if($lottery):?><div class="availability"><span><?=th('Auf der Liste')?></span><strong><?=h((string)$lotto['pool'])?></strong></div><div class="availability"><span><?=th('Offene Slots')?></span><strong><?=h((string)$lotto['open'])?> <?=th('/')?> <?=h((string)count($slots))?></strong></div><?php else:?><div class="availability"><span><?=th('Freie Plätze')?></span><strong><?=h((string)$freeCount)?> <?=th('/')?> <?=h((string)count($slots))?></strong></div><?php endif;?><div class="bar"><i class="fill-<?=$percent?>"></i></div><div class="rule"></div><p class="aside-note"><?=th('Der Workshop ist ehrenamtlich organisiert und kostenlos. Wenn du möchtest, kannst du vor Ort mit dem Workshop-DJ über eine Spende sprechen.')?></p><div class="rule"></div><p class="aside-note"><?=th('Deine Anmeldung ist pseudonym. Der Zugangscode oder Link ist dein Schlüssel zur Buchung.')?></p><a class="manage-link" href="manage.php"><?=th('Meine Buchung verwalten')?></a></aside>
</section>
<footer class="footer"><a href="privacy.php"><?=th('Datenschutzhinweis')?></a><a href="https://github.com/minmonkollektiv" target="_blank" rel="noopener noreferrer"><?=th('DJ WORKSHOP · DATENARM ENTWORFEN')?></a><a href="admin.php"><?=th('Admin')?></a></footer>
</main></body></html>
