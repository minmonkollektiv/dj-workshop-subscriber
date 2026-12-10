<?php
declare(strict_types=1);
require __DIR__.'/lib.php';

$event=workshop();
$db=db();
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
        if(currentTime()>=new DateTimeImmutable($booking['slot_start'],new DateTimeZone('Europe/Berlin'))){flash('error','Änderungen sind nur bis zum Beginn des gebuchten Slots möglich.');redirectTo('manage.php');}
        if($action==='cancel'){
            $db->prepare('DELETE FROM bookings WHERE id=?')->execute([$booking['id']]);
            unset($_SESSION['manage_booking']);flash('ok','Deine Buchung wurde abgesagt.');redirectTo('index.php');
        }
        $target=(string)($_POST['slot_start']??'');
        if(!in_array($target,slotStarts($event),true)||new DateTimeImmutable($target,new DateTimeZone('Europe/Berlin'))<=currentTime()){
            flash('error','Dieser Slot ist nicht verfuegbar.');redirectTo('manage.php');
        }
        try{
            $db->beginTransaction();$lockedEvent=$db->query('SELECT * FROM workshop WHERE id=1 FOR UPDATE')->fetch();
            if(!$lockedEvent||!in_array($target,slotStarts($lockedEvent),true)||new DateTimeImmutable($target,new DateTimeZone('Europe/Berlin'))<=currentTime())throw new RuntimeException('Slot nicht mehr verfuegbar.');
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
        if(!in_array($target,slotStarts($event),true)||new DateTimeImmutable($target,new DateTimeZone('Europe/Berlin'))<=currentTime()){flash('error','Bitte wähle einen freien Slot in der Zukunft.');redirectTo('index.php#signup');}
        $token=randomToken();$success=false;
        try{
            $db->beginTransaction();$locked=$db->query('SELECT * FROM workshop WHERE id=1 FOR UPDATE')->fetch();
            if(!$locked||!in_array($target,slotStarts($locked),true))throw new RuntimeException('Slotplan geaendert.');
            $stmt=$db->prepare('INSERT INTO bookings(workshop_id,dj_name,dj_name_norm,slot_start,manage_hash,created_at) VALUES(1,?,?,?,?,NOW())');
            $stmt->execute([$name,djNameNorm($name),$target,tokenHash($token)]);$db->commit();$success=true;
        }catch(Throwable $e){if($db->inTransaction())$db->rollBack();}
        if(!$success){flash('error','Dieser DJ-Name oder Slot ist bereits vergeben. Bitte wähle einen anderen Slot oder Namen.');redirectTo('index.php#signup');}
        if($email!==''){
            if(sendBookingMail($email,manageUrl($token),false,['title'=>$event['title'],'slot'=>$target])){flash('ok','Dein Platz für '.displayDate(substr($target,0,10)).' um '.formatSlot($target).' Uhr ist reserviert. Der persönliche Verwaltungslink wurde an die angegebene Adresse gesendet.');}
            else{flash('warn','Dein Platz für '.displayDate(substr($target,0,10)).' um '.formatSlot($target).' Uhr ist reserviert, aber der E-Mail-Versand ist fehlgeschlagen. Dein Zugangscode wird einmal hier angezeigt: '.$token);}
        }else{flash('secret','Dein Platz für '.displayDate(substr($target,0,10)).' um '.formatSlot($target).' Uhr ist reserviert. Bewahre diesen Verwaltungscode sicher auf; er wird nicht erneut angezeigt: '.$token);}
        redirectTo('index.php#signup');
    }
}
$event=workshop();
$slots=slotStarts($event);
$bookedStmt=$db->query('SELECT slot_start FROM bookings');
$booked=array_fill_keys(array_column($bookedStmt->fetchAll(),'slot_start'),true);
$freeCount=0;foreach($slots as $slot)if(!isset($booked[$slot])&&new DateTimeImmutable($slot,new DateTimeZone('Europe/Berlin'))>currentTime())$freeCount++;
$atStart=currentTime()>=new DateTimeImmutable($event['workshop_date'].' '.$event['start_time'],new DateTimeZone('Europe/Berlin'));
$canSignup=!$atStart&&!isPastPurgeDate($event);
$percent=count($slots)?(int)(floor(100*($freeCount/count($slots))/10)*10):0;
$lastSlot=end($slots);$eventEnd=(new DateTimeImmutable($lastSlot,new DateTimeZone('Europe/Berlin')))->modify('+'.(int)$event['duration_minutes'].' minutes')->format('H:i');
?>
<!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="theme-color" content="#101210"><title><?=h($event['title'])?></title><link rel="stylesheet" href="assets/app.css"><script defer src="assets/app.js"></script><script type="module" src="assets/manage-link.mjs"></script></head><body>
<main class="wrap">
<header class="topbar"><a class="brand" href="index.php"><span class="brandmark">D</span><span><?=h(strtoupper($event['title']))?><small>DJ WORKSHOP · OPEN DECKS</small></span></a><a class="admin-link" href="https://www.minmon.de" target="_blank" rel="noopener noreferrer">MINMON KOLLEKTIV ↗</a></header>
<section class="hero"><div><p class="eyebrow">Vinyl · Plattenspieler · gemeinsames Lernen</p><h1><?=h($event['claim']?:'Just Vinyl.')?></h1><div class="eventline"><div class="eventbit"><b><?=h(strtoupper(displayDate($event['workshop_date'])))?></b><small>Nächster Workshop</small></div><div class="eventbit"><b><?php if($event['venue_site_url']):?><a class="venue-link" href="<?=h($event['venue_site_url'])?>" target="_blank" rel="noopener noreferrer"><?=h($event['venue']?:'Ort ansehen')?></a><?php else:?><?=h($event['venue']?:'Ort folgt')?><?php endif;?></b><small><?php if($event['venue_url']):?><a class="map-link" href="<?=h($event['venue_url'])?>" target="_blank" rel="noopener noreferrer">Karte ansehen ↗</a><?php else:?>Workshop-Ort<?php endif;?></small></div></div></div><p class="hero-copy"><?=nl2br(h($event['description']?:'Ein offener Einstieg ins Auflegen: Gemeinsam lernen wir, Lieblingsplatten am Mixer zu verbinden. Bring ein paar Vinyls mit; Vorkenntnisse brauchst du nicht. Du kannst auch einfach zuhören, zuschauen und mit anderen über Musik sprechen.'))?></p></section>
<?php if($notice):?><div class="notice <?=h($notice['kind'])?>"><?=nl2br(h($notice['message']))?></div><?php endif;?>
<section class="content">
<div>
<div class="panel" id="signup">
<div class="section-head"><div><h2>Reservier deinen Platz</h2><p>Ein Slot pro DJ-Name ·<?=h((string)$event['duration_minutes'])?> Minuten je Slot</p></div><span class="step">01 / 02</span></div>
<?php if(!$canSignup):?><div class="notice">Die Anmeldung für diesen Workshop ist geschlossen.</div><?php elseif($freeCount===0):?><div class="notice">Alle Plaetze sind belegt. Eine Warteliste gibt es für diesen Workshop nicht.</div><?php else:?>
<form method="post" class="booking-form"><input type="hidden" name="action" value="book"><?=csrfField()?>
<div class="slots">
<?php foreach($slots as $i=>$slot):$isBooked=isset($booked[$slot])||new DateTimeImmutable($slot,new DateTimeZone('Europe/Berlin'))<=currentTime();?>
<label class="slot <?= $isBooked?'is-full':'' ?>"><input type="radio" name="slot_start" value="<?=h($slot)?>" required <?= $isBooked?'disabled':'' ?>><span class="slot-time"><?=h(formatSlot($slot))?></span><span class="slot-state"><?=$isBooked?'Belegt':h((string)$event['duration_minutes']).' Min.'?></span></label>
<?php endforeach;?>
</div>
<div class="form-grid">
<div class="field"><label for="dj_name">DJ-Name</label><input id="dj_name" name="dj_name" maxlength="32" autocomplete="nickname" required placeholder="z. B. sideA"></div>
<div class="field"><label for="email">E-Mail für den Verwaltungslink <small>(optional)</small></label><input id="email" name="email" type="email" autocomplete="email" placeholder="name@example.org"><span class="hint">Die Adresse wird nach dem Versand nicht in der App gespeichert. Ohne E-Mail wird dein Verwaltungscode einmal angezeigt.</span></div>
<div class="full form-actions"><span class="hint">Deine Angaben werden gemaess <a href="privacy.php">Datenschutzhinweis</a> verarbeitet.</span><button class="button" type="submit">Slot reservieren ↗</button></div>
</div></form>
<?php endif;?>
</div>
</div>
<aside class="panel summary"><p class="eyebrow">NAECHSTER TERMIN</p><h2><?=h(displayDate($event['workshop_date']))?></h2><p><?=h(formatSlot($slots[0]))?>–<?=h(formatSlot(end($slots)))?> · <?php if($event['venue_site_url']):?><a class="venue-link" href="<?=h($event['venue_site_url'])?>" target="_blank" rel="noopener noreferrer"><?=h($event['venue']?:'Ort ansehen')?></a><?php else:?><?=h($event['venue']?:'Ort folgt')?><?php endif;?></p><?php if($event['venue_url']):?><a class="map-link" href="<?=h($event['venue_url'])?>" target="_blank" rel="noopener noreferrer">Karte ansehen ↗</a><?php endif;?><div class="rule"></div><div class="availability"><span>Freie Plaetze</span><strong><?=h((string)$freeCount)?> / <?=h((string)count($slots))?></strong></div><div class="bar"><i class="fill-<?=$percent?>"></i></div><div class="rule"></div><p class="aside-note">Der Workshop ist ehrenamtlich organisiert und kostenlos. Wenn du möchtest, kannst du vor Ort mit dem Workshop-DJ über eine Spende sprechen.</p><div class="rule"></div><p class="aside-note">Deine Anmeldung ist pseudonym. Der Zugangscode oder Link ist dein Schlüssel zur Buchung.</p><a class="manage-link" href="manage.php">Meine Buchung verwalten</a></aside>
</section>
<footer class="footer"><a href="privacy.php">Datenschutzhinweis</a><span>DJ WORKSHOP · DATENARM ENTWORFEN</span><a href="admin.php">Admin</a></footer>
</main></body></html>
