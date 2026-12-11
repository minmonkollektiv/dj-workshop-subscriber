<?php
declare(strict_types=1);
require __DIR__.'/lib.php';

function saveAppConfig(array $changes):void{
    global $config;
    $next=array_replace_recursive($config,$changes);
    $tmp=__DIR__.'/.config-'.bin2hex(random_bytes(8)).'.tmp';
    $text="<?php\nreturn ".var_export($next,true).";\n";
    if(file_put_contents($tmp,$text,LOCK_EX)===false||!rename($tmp,__DIR__.'/config.php'))throw new RuntimeException('Konfiguration konnte nicht gespeichert werden.');
    @chmod(__DIR__.'/config.php',0600);$config=$next;
}
// Actions of the Einstellungen page; they are locked while the workshop runs unless unlocked for the session.
const SETTINGS_ACTIONS=['save_workshop','cancel_schedule_plan','apply_schedule','save_mail','test_mail','save_timezone','change_password'];
function settingsLocked():bool{return adminLoggedIn()&&empty($_SESSION['settings_unlocked'])&&workshopRunning(workshop(),currentTime());}
$pdo=db();$error='';$notice=takeFlash();
if(adminLoggedIn()&&!schemaIsCurrent()){
    // One-time upgrade of older installs; runs only for the logged-in admin, never on public requests.
    try{migrateSchema($pdo);}catch(Throwable $e){$error='Datenbank-Update fehlgeschlagen. Der Datenbanknutzer braucht einmalig ALTER-Rechte für die Tabelle workshop.';}
    if($error===''){try{saveAppConfig(['schema_version'=>SCHEMA_VERSION]);}catch(Throwable $e){/* Migration is idempotent and is retried on the next admin visit. */}}
}
if($_SERVER['REQUEST_METHOD']==='POST'){
    $action=(string)($_POST['action']??'');
    if($action==='login'){
        requireCsrf();
        if(!mayAttemptAdminLogin()){$error='Zu viele Versuche. Bitte warte 15 Minuten.';recordAdminAccess(false);}
        elseif(password_verify((string)($_POST['password']??''),(string)$config['admin_hash'])){
            session_regenerate_id(true);$_SESSION['admin_ok']=true;$_SESSION['csrf']=bin2hex(random_bytes(32));recordAdminAccess(true);redirectTo('admin.php');
        }else{recordFailedAdminAttempt();recordAdminAccess(false);$error='Anmeldung fehlgeschlagen.';}
    }elseif($action==='logout'){
        requireAdmin();requireCsrf();unset($_SESSION['admin_ok']);session_regenerate_id(true);redirectTo('admin.php');
    }else{
        requireAdmin();requireCsrf();
        try{
            if($action==='unlock_settings'){
                $_SESSION['settings_unlocked']=true;
                flash('warn','Einstellungen für diese Sitzung entsperrt. Änderungen wirken sofort auf den laufenden Workshop.');redirectTo('admin.php?view=settings');
            }
            if(settingsLocked()&&in_array($action,SETTINGS_ACTIONS,true))throw new RuntimeException('Der Workshop läuft: Die Einstellungen sind gesperrt. Entsperre sie zuerst mit „Trotzdem bearbeiten“.');
            if($action==='save_workshop'){
                $pdo->beginTransaction();$pdo->query('SELECT id FROM workshop WHERE id=1 FOR UPDATE')->fetch();$old=workshop();
                $new=[
                    'title'=>trim((string)($_POST['title']??'')),
                    'claim'=>trim((string)($_POST['claim']??'')),
                    'description'=>trim((string)($_POST['description']??'')),
                    'venue'=>trim((string)($_POST['venue']??'')),
                    'venue_url'=>trim((string)($_POST['venue_url']??'')),
                    'venue_site_url'=>trim((string)($_POST['venue_site_url']??'')),
                    'workshop_date'=>trim((string)($_POST['workshop_date']??'')),
                    'start_time'=>trim((string)($_POST['start_time']??'')),
                    'slot_count'=>(int)($_POST['slot_count']??0),
                    'duration_minutes'=>(int)($_POST['duration_minutes']??0),
                    'break_minutes'=>(int)($_POST['break_minutes']??0),
                ];
                $bookingCount=(int)$pdo->query('SELECT COUNT(*) FROM bookings')->fetchColumn();
                // The mode select is disabled (and not submitted) while bookings exist: switching needs a clean start.
                $mode=(string)($_POST['booking_mode']??$old['booking_mode']);
                if(!isset(BOOKING_MODES[$mode]))throw new RuntimeException('Bitte wähle einen gültigen Anmeldemodus.');
                if($mode!==$old['booking_mode']&&$bookingCount>0)throw new RuntimeException('Der Anmeldemodus lässt sich nur ohne Buchungen wechseln. Setze die Buchungen zuerst unter „Manuelles Zurücksetzen“ zurück.');
                // Lostopf: once a DJ has been drawn the schedule is fixed; its fields are disabled and not submitted.
                $scheduleLocked=isLottery($old)&&(int)$pdo->query('SELECT COUNT(*) FROM bookings WHERE slot_start IS NOT NULL')->fetchColumn()>0;
                if($scheduleLocked)foreach(['workshop_date','start_time','slot_count','duration_minutes','break_minutes'] as $k)$new[$k]=$old[$k];
                if($new['title']===''||strlen($new['title'])>120||$new['claim']===''||strlen($new['claim'])>120||strlen($new['description'])>1000||strlen($new['venue'])>160||!validHttpUrl($new['venue_url'])||!validHttpUrl($new['venue_site_url'])||(!$scheduleLocked&&!validSchedule($new['workshop_date'],$new['start_time'],$new['slot_count'],$new['duration_minutes'],$new['break_minutes'])))throw new RuntimeException('Bitte prüfe Workshop-Titel, Ort und Slot-Einstellungen.');
                $privacy=['privacy_name'=>trim((string)($_POST['privacy_name']??'')),'privacy_contact'=>trim((string)($_POST['privacy_contact']??''))];
                if(strlen($privacy['privacy_name'])>160||strlen($privacy['privacy_contact'])>200)throw new RuntimeException('Bitte prüfe die Angaben zur verantwortlichen Stelle.');
                saveAppConfig($privacy);
                $proposal=$old;foreach($new as $k=>$v)$proposal[$k]=$v;
                $newSlots=slotStarts($proposal);
                $booked=$pdo->query('SELECT id,slot_start FROM bookings WHERE slot_start IS NOT NULL ORDER BY slot_start')->fetchAll();
                $invalid=array_values(array_filter($booked,fn($b)=>!in_array($b['slot_start'],$newSlots,true)));
                if($invalid){$_SESSION['schedule_plan']=$new;$pdo->commit();flash('warn','Der vorgeschlagene Zeitplan betrifft '.count($invalid).' Buchung(en). Weise sie im Pruefschritt einem neuen Slot zu oder sage sie dort ab.');redirectTo('admin.php?view=settings#schedule-review');}
                $s=$pdo->prepare('UPDATE workshop SET title=?,claim=?,description=?,venue=?,venue_url=?,venue_site_url=?,workshop_date=?,start_time=?,slot_count=?,duration_minutes=?,break_minutes=?,booking_mode=?,updated_at=NOW() WHERE id=1');
                $s->execute([$new['title'],$new['claim'],$new['description'],$new['venue'],$new['venue_url'],$new['venue_site_url'],$new['workshop_date'],$new['start_time'],$new['slot_count'],$new['duration_minutes'],$new['break_minutes'],$mode]);$pdo->commit();
                unset($_SESSION['schedule_plan']);flash('ok','Workshop-Einstellungen gespeichert.');redirectTo('admin.php?view=settings#workshop');
            }
            if($action==='cancel_schedule_plan'){unset($_SESSION['schedule_plan']);flash('ok','Zeitplanvorschlag verworfen.');redirectTo('admin.php?view=settings#workshop');}
            if($action==='apply_schedule'){
                $new=$_SESSION['schedule_plan']??null;if(!is_array($new))throw new RuntimeException('Kein Zeitplan wartet auf Bestaetigung.');
                $pdo->beginTransaction();$pdo->query('SELECT id FROM workshop WHERE id=1 FOR UPDATE')->fetch();$old=workshop();$proposal=$old;foreach($new as $k=>$v)$proposal[$k]=$v;
                if(!validSchedule($new['workshop_date'],$new['start_time'],(int)$new['slot_count'],(int)$new['duration_minutes'],(int)$new['break_minutes']))throw new RuntimeException('Der vorgeschlagene Zeitplan ist ungueltig.');
                $newSlots=slotStarts($proposal);$rows=$pdo->query('SELECT * FROM bookings ORDER BY id FOR UPDATE')->fetchAll();$mapping=$_POST['mapping']??[];$kept=[];$used=[];$cancelled=0;
                foreach($rows as $row){$target=$row['slot_start'];if(!in_array($target,$newSlots,true)){$choice=is_array($mapping)?(string)($mapping[(string)$row['id']]??''):'';if($choice==='cancel'){$cancelled++;continue;}if(!in_array($choice,$newSlots,true))throw new RuntimeException('Bitte fuer jede betroffene Buchung einen Slot waehlen oder Absage auswaehlen.');$target=$choice;}
                    if(new DateTimeImmutable($target,appTimezone())<=currentTime())throw new RuntimeException('Buchungen koennen nur auf zukuenftige Slots gelegt werden.');
                    if(isset($used[$target]))throw new RuntimeException('Mehrere Buchungen wurden demselben Slot zugewiesen.');$used[$target]=true;$row['slot_start']=$target;$kept[]=$row;
                }
                $pdo->exec('DELETE FROM bookings');$insert=$pdo->prepare('INSERT INTO bookings(id,workshop_id,dj_name,dj_name_norm,slot_start,manage_hash,created_at) VALUES(?,?,?,?,?,?,?)');
                foreach($kept as $row)$insert->execute([$row['id'],$row['workshop_id'],$row['dj_name'],$row['dj_name_norm'],$row['slot_start'],$row['manage_hash'],$row['created_at']]);
                $s=$pdo->prepare('UPDATE workshop SET title=?,claim=?,description=?,venue=?,venue_url=?,venue_site_url=?,workshop_date=?,start_time=?,slot_count=?,duration_minutes=?,break_minutes=?,updated_at=NOW() WHERE id=1');
                $s->execute([$new['title'],$new['claim']??$old['claim'],$new['description'],$new['venue'],$new['venue_url'],$new['venue_site_url']??$old['venue_site_url'],$new['workshop_date'],$new['start_time'],$new['slot_count'],$new['duration_minutes'],$new['break_minutes']]);$pdo->commit();unset($_SESSION['schedule_plan']);
                flash('ok','Zeitplan gespeichert; '.count($kept).' Buchung(en) behalten, '.$cancelled.' abgesagt.');redirectTo('admin.php?view=day#bookings');
            }
            if($action==='update_booking'){
                $id=(int)($_POST['booking_id']??0);$name=trim((string)($_POST['dj_name']??''));$target=(string)($_POST['slot_start']??'');
                if(isLottery(workshop())){
                    // Lostopf: the admin edits names only; slots come from the draw.
                    if(!validDjName($name))throw new RuntimeException('Bitte prüfe den DJ-Namen.');
                    try{$pdo->prepare('UPDATE bookings SET dj_name=?,dj_name_norm=? WHERE id=?')->execute([$name,djNameNorm($name),$id]);}catch(PDOException $e){throw new RuntimeException('Dieser DJ-Name ist bereits auf der Liste.');}
                    flash('ok','Eintrag aktualisiert.');redirectTo('admin.php?view=day#bookings');
                }
                if(!validDjName($name)||!in_array($target,slotStarts(),true))throw new RuntimeException('Bitte prüfe DJ-Name und Zielslot.');
                $s=$pdo->prepare('UPDATE bookings SET dj_name=?,dj_name_norm=?,slot_start=? WHERE id=?');$s->execute([$name,djNameNorm($name),$target,$id]);
                flash('ok','Buchung aktualisiert.');redirectTo('admin.php?view=day#bookings');
            }
            if($action==='delete_booking'){
                $pdo->prepare('DELETE FROM bookings WHERE id=?')->execute([(int)($_POST['booking_id']??0)]);
                flash('ok',isLottery(workshop())?'Eintrag entfernt.':'Buchung abgesagt.');redirectTo('admin.php?view=day#bookings');
            }
            if($action==='add_lottery_entry'){
                // Walk-ins without a phone: the entry gets no usable management code ("Zugang erneuern" can create one).
                $name=trim((string)($_POST['dj_name']??''));
                if(!isLottery(workshop()))throw new RuntimeException('Einträge von Hand gibt es nur im Lostopf.');
                if(!validDjName($name))throw new RuntimeException('Bitte prüfe den DJ-Namen.');
                try{$pdo->prepare('INSERT INTO bookings(workshop_id,dj_name,dj_name_norm,slot_start,manage_hash,created_at) VALUES(1,?,?,NULL,?,NOW())')->execute([$name,djNameNorm($name),tokenHash(randomToken())]);}
                catch(PDOException $e){throw new RuntimeException('Dieser DJ-Name ist bereits auf der Liste.');}
                flash('ok',$name.' ist im Lostopf.');redirectTo('admin.php?view=day#bookings');
            }
            if($action==='redraw_next'){
                // "Nicht da": the next DJ leaves the list and a replacement is drawn straight away.
                $ev=workshop();
                $s=$pdo->prepare('SELECT * FROM bookings WHERE id=?');$s->execute([(int)($_POST['booking_id']??0)]);$b=$s->fetch();
                if(!isLottery($ev)||!$b||lotteryStatus($b['slot_start'],$ev,currentTime())!=='next')throw new RuntimeException('Neu ziehen geht nur für den DJ, der als Nächstes dran ist.');
                $pdo->prepare('DELETE FROM bookings WHERE id=?')->execute([$b['id']]);
                runLotteryDraw($ev,null,[$b['slot_start']]); // only this slot, not an empty running one
                $s=$pdo->prepare('SELECT dj_name FROM bookings WHERE slot_start=?');$s->execute([$b['slot_start']]);$drawn=$s->fetchColumn();
                flash('ok',$drawn!==false?$b['dj_name'].' ist raus. Neu gezogen: '.$drawn.'.':$b['dj_name'].' ist raus. Der Lostopf ist leer; der Slot wird gezogen, sobald sich jemand einträgt.');
                redirectTo('admin.php?view=day#bookings');
            }
            if($action==='reissue_token'){
                if((string)($_POST['verified']??'')!=='yes')throw new RuntimeException('Bitte bestaetige zuerst die persoenliche Pruefung.');
                $id=(int)($_POST['booking_id']??0);$token=randomToken();
                $s=$pdo->prepare('UPDATE bookings SET manage_hash=? WHERE id=?');$s->execute([tokenHash($token),$id]);
                if($s->rowCount()!==1)throw new RuntimeException('Buchung nicht gefunden.');
                flash('secret','Neuer Verwaltungscode (einmalig anzeigen und der Person direkt mitteilen): '.$token);redirectTo('admin.php?view=day#bookings');
            }
            if($action==='reset_bookings'){
                if((string)($_POST['confirm_reset']??'')!=='RESET')throw new RuntimeException('Tippe RESET zur Bestätigung ein.');
                $pdo->beginTransaction();$pdo->query('SELECT id FROM workshop WHERE id=1 FOR UPDATE')->fetch();$pdo->exec('DELETE FROM bookings');$pdo->commit();unset($_SESSION['schedule_plan']);flash('ok','Alle Buchungen und Verwaltungstokens wurden gelöscht. Workshop-Einstellungen bleiben erhalten.');redirectTo('admin.php?view=day#bookings');
            }
            if($action==='save_mail'){
                $method=(string)($_POST['method']??'smtp');$from=trim((string)($_POST['from_email']??''));$fromName=trim((string)($_POST['from_name']??''));$host=trim((string)($_POST['smtp_host']??''));$port=(int)($_POST['smtp_port']??587);$security=(string)($_POST['smtp_security']??'tls');$user=trim((string)($_POST['smtp_user']??''));$pass=(string)($_POST['smtp_pass']??'');
                if(!in_array($method,['smtp','mail'],true)||!filter_var($from,FILTER_VALIDATE_EMAIL)||($method==='smtp'&&(!validSmtpHost($host)||$port<1||$port>65535||!in_array($security,['tls','ssl'],true))))throw new RuntimeException('Bitte prüfe die Mail-Einstellungen.');
                if($pass==='')$pass=(string)($config['mail']['smtp_pass']??'');
                if($method==='mail'){
                    // The SMTP fields are disabled for mail() and not submitted: keep the stored values for a later switch back.
                    $old=$config['mail']??[];
                    $host=(string)($old['smtp_host']??'');$port=(int)($old['smtp_port']??587);$security=(string)($old['smtp_security']??'tls');$user=(string)($old['smtp_user']??'');$pass=(string)($old['smtp_pass']??'');
                }
                saveAppConfig(['mail'=>['method'=>$method,'from_email'=>$from,'from_name'=>$fromName,'smtp_host'=>$host,'smtp_port'=>$port,'smtp_security'=>$security,'smtp_user'=>$user,'smtp_pass'=>$pass]]);
                flash('ok','Mail-Einstellungen gespeichert.');redirectTo('admin.php?view=settings#mail');
            }
            if($action==='test_mail'){
                $to=trim((string)($_POST['test_to']??''));
                if(!filter_var($to,FILTER_VALIDATE_EMAIL))throw new RuntimeException('Bitte eine gültige Test-E-Mail-Adresse eingeben.');
                if(!sendBookingMail($to,'',true))throw new RuntimeException('Testmail konnte nicht versendet werden. Prüfe Versandart, Zugangsdaten und Absender.');
                flash('ok','Testmail wurde an die eingegebene Adresse übergeben.');redirectTo('admin.php?view=settings#mail');
            }
            if($action==='save_timezone'){
                $timezone=(string)($_POST['timezone']??'');
                if(!validTimezone($timezone))throw new RuntimeException('Bitte eine gültige Zeitzone wählen.');
                saveAppConfig(['timezone'=>$timezone]);flash('ok','Zeitzone gespeichert: '.$timezone);redirectTo('admin.php?view=settings#workshop');
            }
            if($action==='save_live_visuals'){
                $gain=(int)($_POST['mic_gain']??100);$style=(string)($_POST['style']??'');
                if(!isset(LIVE_VISUAL_STYLES[$style]))throw new RuntimeException('Bitte ein Motiv für die Visuals wählen.');
                if($gain<10||$gain>400)throw new RuntimeException('Die Mikrofon-Empfindlichkeit muss zwischen 10 und 400 % liegen.');
                saveAppConfig(['live_visuals'=>['enabled'=>($_POST['enabled']??'')==='1','style'=>$style,'rotate'=>($_POST['rotate']??'')==='1','mic'=>($_POST['mic']??'')==='1','mic_gain'=>$gain]]);
                flash('ok','Live-Visuals gespeichert. Die Live-Anzeige übernimmt die Einstellung beim nächsten Abgleich.');redirectTo('admin.php?view=day#live');
            }
            if($action==='change_password'){
                $current=(string)($_POST['current_password']??'');$new=(string)($_POST['new_password']??'');
                if(!password_verify($current,(string)$config['admin_hash'])||strlen($new)<12)throw new RuntimeException('Aktuelles Passwort prüfen; das neue Passwort braucht mindestens 12 Zeichen.');
                saveAppConfig(['admin_hash'=>password_hash($new,PASSWORD_DEFAULT)]);session_regenerate_id(true);$_SESSION['csrf']=bin2hex(random_bytes(32));flash('ok','Admin-Passwort geaendert.');redirectTo('admin.php?view=settings#account');
            }
        }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();$error=$e->getMessage();}
    }
}
$event=workshop();
if(adminLoggedIn()&&schemaIsCurrent())tryLotteryDraw($event);
$lottery=isLottery($event);
$bookings=$pdo->query('SELECT * FROM bookings ORDER BY slot_start IS NULL,slot_start,id')->fetchAll();
$lotto=$lottery?lotterySummary($event,$bookings,currentTime()):null;
$scheduleLocked=$lottery&&$lotto['drawn']>0;
$slots=slotStarts($event);
$schedulePlan=$_SESSION['schedule_plan']??null;$planEvent=null;$planSlots=[];$affectedBookings=[];$occupiedPlan=[];
if(is_array($schedulePlan)){$planEvent=$event;foreach($schedulePlan as $k=>$v)$planEvent[$k]=$v;$planSlots=slotStarts($planEvent);foreach($bookings as $b){if($b['slot_start']===null)continue;if(!in_array($b['slot_start'],$planSlots,true))$affectedBookings[]=$b;else $occupiedPlan[$b['slot_start']]=true;}}
$statSince=adminStatsStartDate();$statStmt=$pdo->prepare('SELECT access_day,success_count,failure_count FROM admin_access_stats WHERE access_day>=? ORDER BY access_day DESC');$statStmt->execute([$statSince]);$stats=$statStmt->fetchAll();
// Two pages: "Workshop-Tag" (participants, live view) and "Einstellungen". While the workshop runs,
// the admin opens on Workshop-Tag and the settings are read-only until unlocked for the session.
$view=(string)($_GET['view']??'');
if(!in_array($view,['day','settings'],true))$view=workshopRunning($event,currentTime())?'day':'settings';
$settingsLocked=settingsLocked();
$flashNotice=$notice;
if(!$flashNotice)$flashNotice=takeFlash();
?>
<!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="theme-color" content="#101210"><title>Admin · <?=h($event['title'])?></title><link rel="stylesheet" href="assets/app.css"></head><body>
<main class="wrap admin-wrap">
<header class="topbar"><a class="brand" href="index.php"><span class="brandmark">D</span><span><?=h(strtoupper($event['title']))?><small>ADMIN</small></span></a><?php if(adminLoggedIn()):?><form method="post"><input type="hidden" name="action" value="logout"><?=csrfField()?><button class="button logout-button" type="submit">Abmelden</button></form><?php else:?><a class="admin-link" href="index.php">Zur Anmeldung ↗</a><?php endif;?></header>
<?php if(!adminLoggedIn()):?>
<section class="login-panel panel"><p class="eyebrow">ADMIN-BEREICH</p><h1>Anmeldung</h1><?php if($error!==''):?><div class="notice error"><?=h($error)?></div><?php endif;?><form method="post" class="form-grid"><input type="hidden" name="action" value="login"><?=csrfField()?><div class="field full"><label for="password">Admin-Passwort</label><input id="password" name="password" type="password" autocomplete="current-password" required></div><div class="full form-actions"><span class="hint">Der Zugang ist gegen haeufige Fehlversuche begrenzt.</span><button class="button" type="submit">Anmelden</button></div></form></section>
<?php else:?>
<nav class="admin-tabs"><a href="admin.php?view=day"<?=$view==='day'?' class="is-active" aria-current="page"':''?>>Workshop-Tag</a><a href="admin.php?view=settings"<?=$view==='settings'?' class="is-active" aria-current="page"':''?>>Einstellungen<?=$settingsLocked?' · gesperrt':''?></a></nav>
<nav class="admin-nav"><?php if($view==='day'):?><a href="#bookings">Teilnehmer</a><a href="#live">Live-Anzeige</a><?php else:?><a href="#workshop">Workshop</a><a href="#privacy">Datenschutz</a><a href="#stats">Zugriffsstatistik</a><a href="#mail">E-Mail</a><a href="#account">Zugang</a><?php endif;?></nav>
<?php if($flashNotice):?><div class="notice <?=h($flashNotice['kind'])?>"><?=nl2br(h($flashNotice['message']))?></div><?php endif;?><?php if($error!==''):?><div class="notice error"><?=h($error)?></div><?php endif;?>
<?php if($view==='day'):?>
<?php if($lottery):?>
<section class="panel" id="bookings"><div class="section-head"><div><p class="eyebrow">TEILNEHMER · LOSTOPF</p><h2>Lostopf verwalten</h2></div><span class="step"><?=h((string)$lotto['pool'])?> IM LOSTOPF</span></div><p class="hint"><?=h((string)$lotto['open'])?> offene Slots · <?=h((string)$lotto['drawn'])?> gezogen<?php if($lotto['chance']!==null):?> · Chance aktuell ca. <?=h((string)$lotto['chance'])?> %<?php endif;?>. Jeder Slot wird automatisch gezogen, sobald der vorherige beginnt; der erste eine Slotlänge plus Pause vor Beginn. Direkt auswählen lässt sich niemand.</p><p><a class="button secondary" href="print.php" target="_blank" rel="noopener noreferrer">Ablaufplan drucken ↗</a></p>
<form method="post" class="lottery-add"><input type="hidden" name="action" value="add_lottery_entry"><?=csrfField()?><div class="field"><label for="lottery_name">DJ von Hand eintragen <small>(z. B. ohne Handy vor Ort)</small></label><input id="lottery_name" name="dj_name" maxlength="32" required></div><button class="button secondary" type="submit">In den Lostopf</button></form>
<?php if(!$bookings):?><p class="hint">Noch niemand im Lostopf.</p><?php else:?><div class="booking-list"><?php foreach($bookings as $b):$status=lotteryStatus($b['slot_start'],$event,currentTime());$time=$b['slot_start']!==null?formatSlot($b['slot_start']):'';?><article class="booking-row is-lottery"><form method="post" class="admin-booking-edit is-name-only"><input type="hidden" name="action" value="update_booking"><?=csrfField()?><input type="hidden" name="booking_id" value="<?=h((string)$b['id'])?>"><div class="field"><label>DJ-Name</label><input name="dj_name" maxlength="32" value="<?=h($b['dj_name'])?>" required></div><button class="button secondary" type="submit">Speichern</button></form><span class="booking-status<?=$status==='next'?' is-next':''?>"><?=h(match($status){'pool'=>'Im Lostopf','next'=>'Als Nächstes · '.$time,'playing'=>'Spielt · '.$time,default=>'Gespielt · '.$time})?></span><div class="booking-actions"><?php if($status==='next'):?><form method="post" class="delete-booking" data-confirm="<?=h($b['dj_name'])?> ist nicht da? Der Eintrag wird entfernt und sofort neu gezogen."><input type="hidden" name="action" value="redraw_next"><?=csrfField()?><input type="hidden" name="booking_id" value="<?=h((string)$b['id'])?>"><button class="text-button danger" type="submit">Nicht da – neu ziehen</button></form><?php endif;?><details class="reissue-access"><summary>Zugang erneuern</summary><form method="post" data-confirm="Alten Zugang widerrufen und neuen Code erzeugen?"><input type="hidden" name="action" value="reissue_token"><?=csrfField()?><input type="hidden" name="booking_id" value="<?=h((string)$b['id'])?>"><label class="verify-label"><input type="checkbox" name="verified" value="yes" required> Person persoenlich geprueft</label><button class="text-button" type="submit">Neuen Code erzeugen</button></form></details><form method="post" class="delete-booking" data-confirm="<?=h($b['dj_name'])?> aus dem Lostopf entfernen?"><input type="hidden" name="action" value="delete_booking"><?=csrfField()?><input type="hidden" name="booking_id" value="<?=h((string)$b['id'])?>"><button class="text-button danger" type="submit">Entfernen</button></form></div></article><?php endforeach;?></div><?php endif;?><div class="rule"></div><h3>Manuelles Zurücksetzen</h3><p class="hint">Löscht alle Buchungen und Verwaltungstokens sofort. Workshop-Einstellungen bleiben erhalten.</p><form method="post" class="reset-form" data-confirm="Alle Buchungen dauerhaft loeschen?"><input type="hidden" name="action" value="reset_bookings"><?=csrfField()?><div class="field"><label>Zur Bestätigung RESET eintippen</label><input name="confirm_reset" required></div><button class="button danger-button" type="submit">Alle Buchungen loeschen</button></form></section>
<?php else:?>
<section class="panel" id="bookings"><div class="section-head"><div><p class="eyebrow">TEILNEHMER</p><h2>Buchungen bearbeiten</h2></div><span class="step"><?=count($bookings)?> GEBUCHT</span></div><p><a class="button secondary" href="print.php" target="_blank" rel="noopener noreferrer">Ablaufplan drucken ↗</a></p>
<?php if(!$bookings):?><p class="hint">Noch keine Buchungen.</p><?php else:?><div class="booking-list"><?php foreach($bookings as $b):?><article class="booking-row"><form method="post" class="admin-booking-edit"><input type="hidden" name="action" value="update_booking"><?=csrfField()?><input type="hidden" name="booking_id" value="<?=h((string)$b['id'])?>"><div class="field"><label>DJ-Name</label><input name="dj_name" maxlength="32" value="<?=h($b['dj_name'])?>" required></div><div class="field"><label>Slot</label><select name="slot_start"><?php foreach($slots as $slot):$isTaken=false;foreach($bookings as $other)if((int)$other['id']!==(int)$b['id']&&$other['slot_start']===$slot)$isTaken=true;if($isTaken)continue;?><option value="<?=h($slot)?>" <?=$slot===$b['slot_start']?'selected':''?>><?=h(displayDate(substr($slot,0,10)))?> · <?=h(formatSlot($slot))?></option><?php endforeach;?></select></div><button class="button secondary" type="submit">Speichern</button></form><div class="booking-actions"><details class="reissue-access"><summary>Zugang erneuern</summary><form method="post" data-confirm="Alten Zugang widerrufen und neuen Code erzeugen?"><input type="hidden" name="action" value="reissue_token"><?=csrfField()?><input type="hidden" name="booking_id" value="<?=h((string)$b['id'])?>"><label class="verify-label"><input type="checkbox" name="verified" value="yes" required> Person persoenlich geprueft</label><button class="text-button" type="submit">Neuen Code erzeugen</button></form></details><form method="post" class="delete-booking" data-confirm="Buchung von <?=h($b['dj_name'])?> absagen?"><input type="hidden" name="action" value="delete_booking"><?=csrfField()?><input type="hidden" name="booking_id" value="<?=h((string)$b['id'])?>"><button class="text-button danger" type="submit">Absagen</button></form></div></article><?php endforeach;?></div><?php endif;?><div class="rule"></div><h3>Manuelles Zurücksetzen</h3><p class="hint">Löscht alle Buchungen und Verwaltungstokens sofort. Workshop-Einstellungen bleiben erhalten.</p><form method="post" class="reset-form" data-confirm="Alle Buchungen dauerhaft loeschen?"><input type="hidden" name="action" value="reset_bookings"><?=csrfField()?><div class="field"><label>Zur Bestätigung RESET eintippen</label><input name="confirm_reset" required></div><button class="button danger-button" type="submit">Alle Buchungen loeschen</button></form></section>
<?php endif;?>
<section class="panel" id="live"><div class="section-head"><div><p class="eyebrow">BEAMER AN DEN DECKS</p><h2>Live-Anzeige</h2></div></div>
<p class="hint">Öffentliche Ansicht für Beamer oder Monitor an den Decks: aktueller und nächster Slot nach Serverzeit.</p><p><a class="button secondary" href="live.php" target="_blank" rel="noopener noreferrer">Live-Anzeige in neuem Tab öffnen ↗</a></p>
<?php $liveVisuals=liveVisualSettings($config);?><form method="post" class="form-grid"><input type="hidden" name="action" value="save_live_visuals"><?=csrfField()?>
<div class="field"><label for="visuals_enabled">Abstrakte Visuals</label><select id="visuals_enabled" name="enabled"><option value="1" <?=$liveVisuals['enabled']?'selected':''?>>An</option><option value="0" <?=$liveVisuals['enabled']?'':'selected'?>>Aus</option></select></div>
<div class="field"><label for="visuals_style">Motiv</label><select id="visuals_style" name="style"><?php foreach(LIVE_VISUAL_STYLES as $key=>$label):?><option value="<?=h($key)?>" <?=$liveVisuals['style']===$key?'selected':''?>><?=h($label)?></option><?php endforeach;?></select><span class="hint">Zehn abstrakte Motive, alle dezent im Hintergrund. Die Live-Anzeige wechselt beim nächsten Abgleich.</span></div>
<div class="field"><label for="visuals_rotate">Motiv wechseln</label><select id="visuals_rotate" name="rotate"><option value="0" <?=$liveVisuals['rotate']?'':'selected'?>>Ausgewähltes Motiv behalten</option><option value="1" <?=$liveVisuals['rotate']?'selected':''?>>Alle 2 Minuten zufällig wechseln</option></select><span class="hint">Startet mit dem ausgewählten Motiv und blendet dann alle 2 Minuten in ein zufälliges anderes über.</span></div>
<div class="field"><label for="visuals_mic">Mikrofon</label><select id="visuals_mic" name="mic"><option value="1" <?=$liveVisuals['mic']?'selected':''?>>Auf Musik reagieren</option><option value="0" <?=$liveVisuals['mic']?'':'selected'?>>Nicht verwenden (ruhig, zufällig)</option></select></div>
<div class="field"><label for="visuals_gain">Mikrofon-Empfindlichkeit: <output for="visuals_gain" data-range-output="visuals_gain"><?=h((string)$liveVisuals['mic_gain'])?> %</output></label><input id="visuals_gain" class="range" type="range" name="mic_gain" min="10" max="400" step="10" value="<?=h((string)$liveVisuals['mic_gain'])?>" required><span class="range-scale"><span>10 % · laute Anlage</span><span>400 % · leise Anlage</span></span><span class="hint">100 % ist Standard. Bei lauter Anlage nach links, bei leiser nach rechts schieben.</span></div>
<div class="full form-actions"><span class="hint">Das Mikrofon-Signal wird nur im Browser der Live-Anzeige ausgewertet und weder aufgezeichnet noch übertragen. Ohne Mikrofon bewegen sich die Visuals langsam und zufällig.</span><button class="button secondary" type="submit">Visuals speichern</button></div></form>
</section>
<?php else:?>
<?php if($settingsLocked):?><div class="notice warn settings-lock"><span>Der Workshop läuft gerade. Damit nichts versehentlich geändert wird, sind die Einstellungen bis zum Ende des letzten Slots gesperrt.</span><form method="post"><input type="hidden" name="action" value="unlock_settings"><?=csrfField()?><button class="button secondary" type="submit">Trotzdem bearbeiten</button></form></div><?php endif;?>
<fieldset class="settings-fieldset"<?=$settingsLocked?' disabled':''?>>
<?php if($planEvent):?><section class="panel schedule-review" id="schedule-review"><div class="section-head"><div><p class="eyebrow">ZEITPLAN PRUEFEN</p><h2>Betroffene Buchungen zuordnen</h2><p>Der neue Zeitplan wird erst nach dieser Zuordnung gespeichert.</p><?php if(!$affectedBookings):?><p class="hint">Keine Buchungen benoetigen eine neue Zuordnung.</p><?php endif;?></div><span class="step"><?=count($affectedBookings)?> OFFEN</span></div><form method="post"><input type="hidden" name="action" value="apply_schedule"><?=csrfField()?><?php foreach($affectedBookings as $b):?><div class="mapping-row"><div><strong><?=h($b['dj_name'])?></strong><small>Bisher: <?=h(displayDate(substr($b['slot_start'],0,10)))?> · <?=h(formatSlot($b['slot_start']))?></small></div><select name="mapping[<?=h((string)$b['id'])?>]" required><option value="">Neuen Slot waehlen oder absagen</option><?php foreach($planSlots as $slot):if(isset($occupiedPlan[$slot])||new DateTimeImmutable($slot,appTimezone())<=currentTime())continue;?><option value="<?=h($slot)?>"><?=h(displayDate(substr($slot,0,10)))?> · <?=h(formatSlot($slot))?></option><?php endforeach;?><option value="cancel">Buchung absagen</option></select></div><?php endforeach;?><div class="form-actions"><span class="hint">Verwaltungscodes bleiben erhalten; abgesagte Buchungen verlieren ihren Zugang.</span><button class="button" type="submit">Zuordnung speichern</button></div></form><form method="post" class="cancel-plan"><input type="hidden" name="action" value="cancel_schedule_plan"><?=csrfField()?><button class="text-button" type="submit">Vorschlag verwerfen</button></form></section><?php endif;?>
<section class="panel" id="workshop"><div class="section-head"><div><p class="eyebrow">WORKSHOP KONFIGURATION</p><h2>Termineinstellungen</h2></div><span class="step"><?=count($bookings)?> BUCHUNGEN</span></div>
<form method="post" class="form-grid"><input type="hidden" name="action" value="save_workshop"><?=csrfField()?>
<div class="field full"><label>Titel</label><input name="title" maxlength="120" value="<?=h($event['title'])?>" required></div>
<div class="field full"><label>Claim auf der Startseite</label><input name="claim" maxlength="120" value="<?=h($event['claim'])?>" required><span class="hint">Dieser Text erscheint als Hauptüberschrift auf der öffentlichen Anmeldeseite.</span></div>
<div class="field full"><label>Kurzbeschreibung</label><textarea name="description" rows="3" maxlength="1000"><?=h($event['description'])?></textarea></div>
<div class="field" id="privacy"><label>Verantwortliche Stelle (Datenschutz)</label><input name="privacy_name" maxlength="160" value="<?=h((string)($config['privacy_name']??''))?>"><span class="hint">Person oder Organisation. Erscheint im Datenschutzhinweis; bitte vor der Veröffentlichung ausfüllen.</span></div><div class="field"><label>Kontakt für Datenschutzanfragen</label><input name="privacy_contact" maxlength="200" value="<?=h((string)($config['privacy_contact']??''))?>"></div>
<div class="field"><label>Ort</label><input name="venue" maxlength="160" value="<?=h($event['venue'])?>"></div>
<div class="field"><label>Kartenlink (optional)</label><input type="url" name="venue_url" value="<?=h($event['venue_url'])?>"></div>
<div class="field"><label>Webseite des Ortes (optional)</label><input type="url" name="venue_site_url" value="<?=h($event['venue_site_url'])?>"></div>
<div class="field"><label>Datum</label><input type="date" name="workshop_date" value="<?=h($event['workshop_date'])?>" required <?=$scheduleLocked?'disabled':''?>></div>
<div class="field"><label>Startzeit</label><input type="time" name="start_time" value="<?=h(substr($event['start_time'],0,5))?>" required <?=$scheduleLocked?'disabled':''?>></div>
<div class="field"><label>Anzahl Slots (max. 100)</label><input type="number" min="1" max="100" name="slot_count" value="<?=h((string)$event['slot_count'])?>" required <?=$scheduleLocked?'disabled':''?>></div>
<div class="field"><label>Dauer je Slot (Min.)</label><input type="number" min="10" max="180" step="5" name="duration_minutes" value="<?=h((string)$event['duration_minutes'])?>" required <?=$scheduleLocked?'disabled':''?>></div>
<div class="field"><label>Pause zwischen Slots (Min.)</label><input type="number" min="0" max="60" step="5" name="break_minutes" value="<?=h((string)$event['break_minutes'])?>" required <?=$scheduleLocked?'disabled':''?>></div>
<div class="field"><label for="booking_mode">Anmeldemodus</label><select id="booking_mode" name="booking_mode"<?=$bookings?' disabled':''?>><?php foreach(BOOKING_MODES as $key=>$label):?><option value="<?=h($key)?>" <?=$event['booking_mode']===$key?'selected':''?>><?=h($label)?></option><?php endforeach;?></select><span class="hint"><?=$bookings?'Erst nach Zurücksetzen änderbar: Es gibt bereits Buchungen oder Einträge im Lostopf.':'Slot wählen: DJs buchen eine feste Zeit. Lostopf: DJs tragen sich in eine Liste ein, die Reihenfolge wird am Workshoptag zufällig gezogen.'?></span></div>
<div class="full form-actions"><span class="hint"><?=$scheduleLocked?'Der Zeitplan ist gesperrt, weil bereits DJs aus dem Lostopf gezogen wurden. Titel, Texte und Ort bleiben änderbar.':'Zeitplan-Änderungen, die gebuchte Slots verschieben, werden blockiert. Verschiebe oder sage diese Buchungen zuerst einzeln ab.'?></span><button class="button" type="submit">Einstellungen speichern</button></div></form>
<div class="rule"></div><form method="post" class="form-grid"><input type="hidden" name="action" value="save_timezone"><?=csrfField()?>
<div class="field"><label for="timezone">Zeitzone des Workshops</label><select id="timezone" name="timezone" required><?php foreach(DateTimeZone::listIdentifiers() as $zone):?><option value="<?=h($zone)?>" <?=$zone===appTimezone()->getName()?'selected':''?>><?=h($zone)?></option><?php endforeach;?></select></div>
<div class="full form-actions"><span class="hint">Gilt für Buchungsschluss, Live-Anzeige und Löschfristen. Datum und Uhrzeiten der Slots bleiben unverändert und gelten als Ortszeit dieser Zeitzone.</span><button class="button secondary" type="submit">Zeitzone speichern</button></div></form></section>
<section class="panel" id="stats"><div class="section-head"><div><p class="eyebrow">LETZTE 30 TAGE</p><h2>Admin-Zugriffe</h2></div></div><p class="hint">Nur Tagesaggregate. Fuer die Anmeldebegrenzung werden kurzzeitig HMAC-IP-Kennungen genutzt; keine rohen IP-Adressen.</p><div class="stats-list"><?php foreach($stats as $s):?><div class="stat-row"><strong><?=h($s['access_day'])?></strong><span>Erfolgreich <?=h((string)$s['success_count'])?></span><span>Fehlgeschlagen <?=h((string)$s['failure_count'])?></span></div><?php endforeach;?></div></section>
<section class="panel" id="mail"><div class="section-head"><div><p class="eyebrow">VERSAND</p><h2>E-Mail-Einstellungen</h2></div><span class="step"><?=h(strtoupper($config['mail']['method']??'SMTP'))?></span></div>
<form method="post" class="form-grid"><input type="hidden" name="action" value="save_mail"><?=csrfField()?>
<div class="field"><label>Versandart</label><select name="method" data-mail-method><option value="smtp" <?=($config['mail']['method']??'smtp')==='smtp'?'selected':''?>>SMTP (Standard)</option><option value="mail" <?=($config['mail']['method']??'')==='mail'?'selected':''?>>PHP mail()</option></select></div>
<div class="field"><label>Absender-E-Mail</label><input type="email" name="from_email" value="<?=h((string)($config['mail']['from_email']??''))?>" required></div>
<div class="field"><label>Absendername</label><input name="from_name" maxlength="120" value="<?=h((string)($config['mail']['from_name']??''))?>"></div>
<div class="field"><label>SMTP-Server</label><input data-smtp-only name="smtp_host" value="<?=h((string)($config['mail']['smtp_host']??''))?>"></div>
<div class="field"><label>SMTP-Port</label><input data-smtp-only type="number" name="smtp_port" value="<?=h((string)($config['mail']['smtp_port']??587))?>"></div>
<div class="field"><label>Verschlüsselung</label><select name="smtp_security" data-smtp-only><option value="tls" <?=($config['mail']['smtp_security']??'tls')==='tls'?'selected':''?>>STARTTLS</option><option value="ssl" <?=($config['mail']['smtp_security']??'')==='ssl'?'selected':''?>>SSL/TLS</option></select></div>
<div class="field"><label>SMTP-Benutzer</label><input data-smtp-only name="smtp_user" value="<?=h((string)($config['mail']['smtp_user']??''))?>"></div>
<div class="field"><label>Neues SMTP-Passwort (leer = beibehalten)</label><input data-smtp-only type="password" name="smtp_pass" autocomplete="new-password"></div>
<div class="full form-actions"><span class="hint">Empfänger-Adressen werden nicht gespeichert. Versand über SMTP oder PHP mail().</span><button class="button" type="submit">Mail-Einstellungen speichern</button></div></form>
<form method="post" class="test-mail"><input type="hidden" name="action" value="test_mail"><?=csrfField()?><div class="field"><label>Testmail an</label><input type="email" name="test_to" required placeholder="deine-adresse@example.org"></div><button class="button secondary" type="submit">Testmail senden</button></form></section>
<section class="panel" id="account"><div class="section-head"><div><p class="eyebrow">ZUGANG</p><h2>Passwort und Cronjob</h2></div></div><form method="post" class="form-grid"><input type="hidden" name="action" value="change_password"><?=csrfField()?><div class="field"><label>Aktuelles Passwort</label><input type="password" name="current_password" required></div><div class="field"><label>Neues Passwort (mind. 12 Zeichen)</label><input type="password" name="new_password" minlength="12" required autocomplete="new-password"></div><div class="full form-actions"><button class="button" type="submit">Passwort ändern</button></div></form><div class="rule"></div><p class="eyebrow">TÄGLICHER CRONJOB</p><p class="hint">Buchungsdaten werden sieben Tage nach dem Workshop gelöscht. Kopiere diese vertrauliche URL in den KAS-Cronjob:</p><code class="cron-url"><?=h(appBaseUrl().'/cron.php?key='.$config['purge_key'])?></code></section>
</fieldset>
<?php endif;?>
<?php endif;?>
<footer class="footer"><a href="privacy.php">Datenschutzhinweis</a><span>DECKZEIT · ADMIN</span><a href="index.php">Zur öffentlichen Seite</a></footer>
</main><script defer src="assets/app.js"></script></body></html>
