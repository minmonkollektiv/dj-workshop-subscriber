<?php
declare(strict_types=1);
// Part of admin.php; not reachable on its own (see inc/.htaccess).
defined('DJWS_ADMIN')||exit;
// Form actions of the admin area. Each ends with a redirect (PRG) or sets $error for the page.
if($_SERVER['REQUEST_METHOD']==='POST'){
    $action=(string)($_POST['action']??'');
    if($action==='login'){
        requireCsrf();
        if(!mayAttemptAdminLogin()){$error=tr('Zu viele Versuche. Bitte warte 15 Minuten.');recordAdminAccess(false);}
        elseif(password_verify((string)($_POST['password']??''),(string)$config['admin_hash'])){
            session_regenerate_id(true);$_SESSION['admin_ok']=true;$_SESSION['csrf']=bin2hex(random_bytes(32));recordAdminAccess(true);redirectTo('admin.php');
        }else{recordFailedAdminAttempt();recordAdminAccess(false);$error=tr('Anmeldung fehlgeschlagen.');}
    }elseif($action==='logout'){
        requireAdmin();requireCsrf();unset($_SESSION['admin_ok']);session_regenerate_id(true);redirectTo('admin.php');
    }else{
        requireAdmin();requireCsrf();
        try{
            if($action==='unlock_settings'){
                $_SESSION['settings_unlocked']=true;
                flash('warn',tr('Einstellungen für diese Sitzung entsperrt. Änderungen wirken sofort auf den laufenden Workshop.'));redirectTo('admin.php?view=settings');
            }
            if(!in_array($action,DAY_ACTIONS,true)&&settingsLocked(workshop()))throw new RuntimeException(tr('Der Workshop läuft: Die Einstellungen sind gesperrt. Entsperre sie zuerst mit „Trotzdem bearbeiten“.'));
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
                if(!isset(BOOKING_MODES[$mode]))throw new RuntimeException(tr('Bitte wähle einen gültigen Anmeldemodus.'));
                if($mode!==$old['booking_mode']&&$bookingCount>0)throw new RuntimeException(tr('Der Anmeldemodus lässt sich nur ohne Buchungen wechseln. Setze die Buchungen zuerst unter „Manuelles Zurücksetzen“ zurück.'));
                // Lostopf: once a DJ has been drawn the schedule is fixed; its fields are disabled and not submitted.
                $scheduleLocked=lotteryScheduleFixed($old,bookingRows());
                if($scheduleLocked)foreach(['workshop_date','start_time','slot_count','duration_minutes','break_minutes'] as $k)$new[$k]=$old[$k];
                if($new['title']===''||strlen($new['title'])>120||$new['claim']===''||strlen($new['claim'])>120||strlen($new['description'])>1000||strlen($new['venue'])>160||!validHttpUrl($new['venue_url'])||!validHttpUrl($new['venue_site_url'])||!validSchedule($new['workshop_date'],$new['start_time'],$new['slot_count'],$new['duration_minutes'],$new['break_minutes']))throw new RuntimeException(tr('Bitte prüfe Workshop-Titel, Ort und Slot-Einstellungen.'));
                $privacy=['privacy_name'=>trim((string)($_POST['privacy_name']??'')),'privacy_contact'=>trim((string)($_POST['privacy_contact']??''))];
                if(strlen($privacy['privacy_name'])>160||strlen($privacy['privacy_contact'])>200)throw new RuntimeException(tr('Bitte prüfe die Angaben zur verantwortlichen Stelle.'));
                saveAppConfig($privacy);
                $proposal=$old;foreach($new as $k=>$v)$proposal[$k]=$v;
                $newSlots=slotStarts($proposal);
                $booked=$pdo->query('SELECT id,slot_start FROM bookings WHERE slot_start IS NOT NULL ORDER BY slot_start')->fetchAll();
                $invalid=array_values(array_filter($booked,fn($b)=>!in_array($b['slot_start'],$newSlots,true)));
                if($invalid){$_SESSION['schedule_plan']=$new;$pdo->commit();flash('warn',tr('Der vorgeschlagene Zeitplan betrifft %s Buchung(en). Weise sie im Prüfschritt einem neuen Slot zu oder sage sie dort ab.',count($invalid)));redirectTo('admin.php?view=settings#schedule-review');}
                $s=$pdo->prepare('UPDATE workshop SET title=?,claim=?,description=?,venue=?,venue_url=?,venue_site_url=?,workshop_date=?,start_time=?,slot_count=?,duration_minutes=?,break_minutes=?,booking_mode=?,updated_at=NOW() WHERE id=1');
                $s->execute([$new['title'],$new['claim'],$new['description'],$new['venue'],$new['venue_url'],$new['venue_site_url'],$new['workshop_date'],$new['start_time'],$new['slot_count'],$new['duration_minutes'],$new['break_minutes'],$mode]);$pdo->commit();
                unset($_SESSION['schedule_plan']);flash('ok',tr('Workshop-Einstellungen gespeichert.'));redirectTo('admin.php?view=settings#workshop');
            }
            if($action==='cancel_schedule_plan'){unset($_SESSION['schedule_plan']);flash('ok',tr('Zeitplanvorschlag verworfen.'));redirectTo('admin.php?view=settings#workshop');}
            if($action==='apply_schedule'){
                $new=$_SESSION['schedule_plan']??null;if(!is_array($new))throw new RuntimeException(tr('Kein Zeitplan wartet auf Bestätigung.'));
                $pdo->beginTransaction();$pdo->query('SELECT id FROM workshop WHERE id=1 FOR UPDATE')->fetch();$old=workshop();$proposal=$old;foreach($new as $k=>$v)$proposal[$k]=$v;
                if(!validSchedule($new['workshop_date'],$new['start_time'],(int)$new['slot_count'],(int)$new['duration_minutes'],(int)$new['break_minutes']))throw new RuntimeException(tr('Der vorgeschlagene Zeitplan ist ungültig.'));
                $newSlots=slotStarts($proposal);$rows=$pdo->query('SELECT * FROM bookings ORDER BY id FOR UPDATE')->fetchAll();$mapping=$_POST['mapping']??[];$kept=[];$used=[];$cancelled=0;
                foreach($rows as $row){$target=$row['slot_start'];if(!in_array($target,$newSlots,true)){$choice=is_array($mapping)?(string)($mapping[(string)$row['id']]??''):'';if($choice==='cancel'){$cancelled++;continue;}if(!in_array($choice,$newSlots,true))throw new RuntimeException(tr('Bitte für jede betroffene Buchung einen Slot wählen oder Absage auswählen.'));$target=$choice;}
                    if(new DateTimeImmutable($target,appTimezone())<=currentTime())throw new RuntimeException(tr('Buchungen können nur auf zukünftige Slots gelegt werden.'));
                    if(isset($used[$target]))throw new RuntimeException(tr('Mehrere Buchungen wurden demselben Slot zugewiesen.'));$used[$target]=true;$row['slot_start']=$target;$kept[]=$row;
                }
                $pdo->exec('DELETE FROM bookings');$insert=$pdo->prepare('INSERT INTO bookings(id,workshop_id,dj_name,dj_name_norm,slot_start,manage_hash,created_at) VALUES(?,?,?,?,?,?,?)');
                foreach($kept as $row)$insert->execute([$row['id'],$row['workshop_id'],$row['dj_name'],$row['dj_name_norm'],$row['slot_start'],$row['manage_hash'],$row['created_at']]);
                $s=$pdo->prepare('UPDATE workshop SET title=?,claim=?,description=?,venue=?,venue_url=?,venue_site_url=?,workshop_date=?,start_time=?,slot_count=?,duration_minutes=?,break_minutes=?,updated_at=NOW() WHERE id=1');
                $s->execute([$new['title'],$new['claim']??$old['claim'],$new['description'],$new['venue'],$new['venue_url'],$new['venue_site_url']??$old['venue_site_url'],$new['workshop_date'],$new['start_time'],$new['slot_count'],$new['duration_minutes'],$new['break_minutes']]);$pdo->commit();unset($_SESSION['schedule_plan']);
                flash('ok',tr('Zeitplan gespeichert; %s Buchung(en) behalten, %s abgesagt.',count($kept),$cancelled));redirectTo('admin.php?view=day#bookings');
            }
            if($action==='update_booking'){
                $id=(int)($_POST['booking_id']??0);$name=trim((string)($_POST['dj_name']??''));$target=(string)($_POST['slot_start']??'');
                $lotteryMode=isLottery(workshop()); // Lostopf: the admin edits names only; slots come from the draw.
                if(!validDjName($name)||(!$lotteryMode&&!in_array($target,slotStarts(),true)))throw new RuntimeException(tr($lotteryMode?'Bitte prüfe den DJ-Namen.':'Bitte prüfe DJ-Name und Zielslot.'));
                try{
                    if($lotteryMode)$pdo->prepare('UPDATE bookings SET dj_name=?,dj_name_norm=? WHERE id=?')->execute([$name,djNameNorm($name),$id]);
                    else $pdo->prepare('UPDATE bookings SET dj_name=?,dj_name_norm=?,slot_start=? WHERE id=?')->execute([$name,djNameNorm($name),$target,$id]);
                }catch(PDOException $e){throw new RuntimeException(tr($lotteryMode?'Dieser DJ-Name ist bereits auf der Liste.':'Dieser DJ-Name oder Slot ist bereits vergeben.'));}
                flash('ok',tr($lotteryMode?'Eintrag aktualisiert.':'Buchung aktualisiert.'));redirectTo('admin.php?view=day#bookings');
            }
            if($action==='delete_booking'){
                $pdo->prepare('DELETE FROM bookings WHERE id=?')->execute([(int)($_POST['booking_id']??0)]);
                flash('ok',tr(isLottery(workshop())?'Eintrag entfernt.':'Buchung abgesagt.'));redirectTo('admin.php?view=day#bookings');
            }
            if($action==='add_lottery_entry'){
                // Walk-ins without a phone: the entry gets no usable management code ("Zugang erneuern" can create one).
                $name=trim((string)($_POST['dj_name']??''));
                if(!isLottery(workshop()))throw new RuntimeException(tr('Einträge von Hand gibt es nur im Lostopf.'));
                if(!validDjName($name))throw new RuntimeException(tr('Bitte prüfe den DJ-Namen.'));
                try{$pdo->prepare('INSERT INTO bookings(workshop_id,dj_name,dj_name_norm,slot_start,manage_hash,created_at) VALUES(1,?,?,NULL,?,NOW())')->execute([$name,djNameNorm($name),tokenHash(randomToken())]);}
                catch(PDOException $e){throw new RuntimeException(tr('Dieser DJ-Name ist bereits auf der Liste.'));}
                flash('ok',tr('%s ist im Lostopf.',$name));redirectTo('admin.php?view=day#bookings');
            }
            if($action==='redraw_next'){
                // "Nicht da": the next DJ leaves the list and a replacement is drawn straight away.
                $ev=workshop();
                $s=$pdo->prepare('SELECT * FROM bookings WHERE id=?');$s->execute([(int)($_POST['booking_id']??0)]);$b=$s->fetch();
                if(!isLottery($ev)||!$b||lotteryStatus($b['slot_start'],$ev,currentTime())!=='next')throw new RuntimeException(tr('Neu ziehen geht nur für den DJ, der als Nächstes dran ist.'));
                $pdo->prepare('DELETE FROM bookings WHERE id=?')->execute([$b['id']]);
                runLotteryDraw($ev,null,[$b['slot_start']]); // only this slot, not an empty running one
                $s=$pdo->prepare('SELECT dj_name FROM bookings WHERE slot_start=?');$s->execute([$b['slot_start']]);$drawn=$s->fetchColumn();
                flash('ok',$drawn!==false?tr('%s ist raus. Neu gezogen: %s.',$b['dj_name'],$drawn):tr('%s ist raus. Der Lostopf ist leer; der Slot wird gezogen, sobald sich jemand einträgt.',$b['dj_name']));
                redirectTo('admin.php?view=day#bookings');
            }
            if($action==='reissue_token'){
                if((string)($_POST['verified']??'')!=='yes')throw new RuntimeException(tr('Bitte bestätige zuerst die persönliche Prüfung.'));
                $id=(int)($_POST['booking_id']??0);$token=randomToken();
                $s=$pdo->prepare('UPDATE bookings SET manage_hash=? WHERE id=?');$s->execute([tokenHash($token),$id]);
                if($s->rowCount()!==1)throw new RuntimeException(tr('Buchung nicht gefunden.'));
                flash('secret',tr('Neuer Verwaltungscode (einmalig anzeigen und der Person direkt mitteilen): %s',$token));redirectTo('admin.php?view=day#bookings');
            }
            if($action==='reset_bookings'){
                if((string)($_POST['confirm_reset']??'')!=='RESET')throw new RuntimeException(tr('Tippe RESET zur Bestätigung ein.'));
                $pdo->beginTransaction();$pdo->query('SELECT id FROM workshop WHERE id=1 FOR UPDATE')->fetch();$pdo->exec('DELETE FROM bookings');$pdo->commit();unset($_SESSION['schedule_plan']);flash('ok',tr('Alle Buchungen und Verwaltungstokens wurden gelöscht. Workshop-Einstellungen bleiben erhalten.'));redirectTo('admin.php?view=day#bookings');
            }
            if($action==='save_mail'){
                $method=(string)($_POST['method']??'smtp');$from=trim((string)($_POST['from_email']??''));$fromName=trim((string)($_POST['from_name']??''));$host=trim((string)($_POST['smtp_host']??''));$port=(int)($_POST['smtp_port']??587);$security=(string)($_POST['smtp_security']??'tls');$user=trim((string)($_POST['smtp_user']??''));$pass=(string)($_POST['smtp_pass']??'');
                if(!in_array($method,['smtp','mail'],true)||!filter_var($from,FILTER_VALIDATE_EMAIL)||($method==='smtp'&&(!validSmtpHost($host)||$port<1||$port>65535||!in_array($security,['tls','ssl'],true))))throw new RuntimeException(tr('Bitte prüfe die Mail-Einstellungen.'));
                if($pass==='')$pass=(string)($config['mail']['smtp_pass']??'');
                if($method==='mail'){
                    // The SMTP fields are disabled for mail() and not submitted: keep the stored values for a later switch back.
                    $old=$config['mail']??[];
                    $host=(string)($old['smtp_host']??'');$port=(int)($old['smtp_port']??587);$security=(string)($old['smtp_security']??'tls');$user=(string)($old['smtp_user']??'');$pass=(string)($old['smtp_pass']??'');
                }
                saveAppConfig(['mail'=>['method'=>$method,'from_email'=>$from,'from_name'=>$fromName,'smtp_host'=>$host,'smtp_port'=>$port,'smtp_security'=>$security,'smtp_user'=>$user,'smtp_pass'=>$pass]]);
                flash('ok',tr('Mail-Einstellungen gespeichert.'));redirectTo('admin.php?view=settings#mail');
            }
            if($action==='test_mail'){
                $to=trim((string)($_POST['test_to']??''));
                if(!filter_var($to,FILTER_VALIDATE_EMAIL))throw new RuntimeException(tr('Bitte eine gültige Test-E-Mail-Adresse eingeben.'));
                if(!sendBookingMail($to,'',true))throw new RuntimeException(tr('Testmail konnte nicht versendet werden. Prüfe Versandart, Zugangsdaten und Absender.'));
                flash('ok',tr('Testmail wurde an die eingegebene Adresse übergeben.'));redirectTo('admin.php?view=settings#mail');
            }
            if($action==='save_timezone'){
                $timezone=(string)($_POST['timezone']??'');
                if(!validTimezone($timezone))throw new RuntimeException(tr('Bitte eine gültige Zeitzone wählen.'));
                saveAppConfig(['timezone'=>$timezone]);flash('ok',tr('Zeitzone gespeichert: %s',$timezone));redirectTo('admin.php?view=settings#workshop');
            }
            if($action==='save_live_visuals'){
                $gain=(int)($_POST['mic_gain']??100);$style=(string)($_POST['style']??'');
                if(!isset(LIVE_VISUAL_STYLES[$style]))throw new RuntimeException(tr('Bitte ein Motiv für die Visuals wählen.'));
                if($gain<10||$gain>400)throw new RuntimeException(tr('Die Mikrofon-Empfindlichkeit muss zwischen 10 und 400 % liegen.'));
                saveAppConfig(['live_visuals'=>['enabled'=>($_POST['enabled']??'')==='1','style'=>$style,'rotate'=>($_POST['rotate']??'')==='1','mic'=>($_POST['mic']??'')==='1','mic_gain'=>$gain]]);
                flash('ok',tr('Live-Visuals gespeichert. Die Live-Anzeige übernimmt die Einstellung beim nächsten Abgleich.'));redirectTo('admin.php?view=day#live');
            }
            if($action==='change_password'){
                $current=(string)($_POST['current_password']??'');$new=(string)($_POST['new_password']??'');
                if(!password_verify($current,(string)$config['admin_hash'])||strlen($new)<12)throw new RuntimeException(tr('Aktuelles Passwort prüfen; das neue Passwort braucht mindestens 12 Zeichen.'));
                saveAppConfig(['admin_hash'=>password_hash($new,PASSWORD_DEFAULT)]);session_regenerate_id(true);$_SESSION['csrf']=bin2hex(random_bytes(32));flash('ok',tr('Admin-Passwort geändert.'));redirectTo('admin.php?view=settings#account');
            }
        }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();$error=$e->getMessage();}
    }
}
