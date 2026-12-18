<?php
declare(strict_types=1);
require_once __DIR__.'/validation.php';
require_once __DIR__.'/translations.php';
if(PHP_VERSION_ID<80200){http_response_code(500);exit(tr('PHP 8.2 oder neuer wird benötigt.'));}
header('Cache-Control: no-store, private');
if (is_file(__DIR__.'/config.php')) { header('Location: admin.php'); exit; }
session_name('djws_install');
session_set_cookie_params(['lifetime'=>0,'path'=>'/','secure'=>(!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off'),'httponly'=>true,'samesite'=>'Strict']);
session_start();
if (empty($_SESSION['csrf'])) $_SESSION['csrf']=bin2hex(random_bytes(32));
$error='';
$done=false;
$cronUrl='';
function esc(string $v):string{return htmlspecialchars($v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
if($_SERVER['REQUEST_METHOD']==='POST'){
    if(!hash_equals((string)$_SESSION['csrf'],(string)($_POST['csrf']??''))){$error=tr('Sitzung abgelaufen. Bitte lade die Seite neu.');}
    elseif(!function_exists('random_bytes')||!extension_loaded('pdo_mysql')||!extension_loaded('openssl')||!extension_loaded('mbstring')){$error=tr('Auf dem Hosting fehlen pdo_mysql, OpenSSL oder mbstring.');}
    else{
        $host=trim((string)($_POST['db_host']??''));
        $dbname=trim((string)($_POST['db_name']??''));
        $dbuser=trim((string)($_POST['db_user']??''));
        $dbpass=(string)($_POST['db_pass']??'');
        $adminPass=(string)($_POST['admin_pass']??'');
        $base=trim((string)($_POST['base_url']??''));
        $title=trim((string)($_POST['title']??''));
        $description=trim((string)($_POST['description']??''));
        $venue=trim((string)($_POST['venue']??''));
        $venueUrl=trim((string)($_POST['venue_url']??''));
        $venueSiteUrl=trim((string)($_POST['venue_site_url']??''));
        $date=trim((string)($_POST['workshop_date']??''));
        $start=trim((string)($_POST['start_time']??''));
        $timezone=trim((string)($_POST['timezone']??DEFAULT_TIMEZONE));
        if(validTimezone($timezone))date_default_timezone_set($timezone); // validSchedule checks the date in this zone
        $count=(int)($_POST['slot_count']??0);
        $duration=(int)($_POST['duration']??0);
        $break=(int)($_POST['break_minutes']??0);
        $from=trim((string)($_POST['from_email']??''));
        $fromName=trim((string)($_POST['from_name']??''));
        $method=(string)($_POST['mail_method']??'smtp');
        $privacyName=trim((string)($_POST['privacy_name']??''));
        $privacyContact=trim((string)($_POST['privacy_contact']??''));
        $smtpHost=trim((string)($_POST['smtp_host']??''));
        $smtpPort=(int)($_POST['smtp_port']??587);
        $smtpSecurity=(string)($_POST['smtp_security']??'tls');
        $smtpUser=trim((string)($_POST['smtp_user']??''));
        $smtpPass=(string)($_POST['smtp_pass']??'');
        if($host===''||!preg_match('/^[A-Za-z0-9._:-]{1,253}$/',$host)||$dbname===''||!preg_match('/^[A-Za-z0-9_]{1,64}$/',$dbname)||$dbuser===''||!preg_match('/^[A-Za-z0-9_]{1,64}$/',$dbuser)||$adminPass===''||!validHttpUrl($base)||strtolower((string)parse_url($base,PHP_URL_SCHEME))!=='https'||parse_url($base,PHP_URL_QUERY)!==null||parse_url($base,PHP_URL_FRAGMENT)!==null)$error=tr('Bitte Datenbank, Admin-Passwort und eine gültige HTTPS-Basisadresse angeben.');
        elseif(strlen($adminPass)<12)$error=tr('Das Admin-Passwort muss mindestens 12 Zeichen haben.');
        elseif(!validTimezone($timezone))$error=tr('Bitte eine gültige Zeitzone wählen.');
        elseif($title===''||strlen($title)>120||$count<1||$count>100||$duration<10||$duration>180||$break<0||$break>60||!validSchedule($date,$start,$count,$duration,$break))$error=tr('Bitte prüfe Titel, Datum und Slot-Einstellungen.');
        elseif(($venueUrl!==''&&!validHttpUrl($venueUrl))||($venueSiteUrl!==''&&!validHttpUrl($venueSiteUrl)))$error=tr('Kartenlink und Ortswebseite müssen gültige HTTP(S)-Adressen sein.');
        elseif(!in_array($method,['smtp','mail'],true)||!filter_var($from,FILTER_VALIDATE_EMAIL))$error=tr('Bitte Versandart und Absender-E-Mail prüfen.');
        elseif($method==='smtp'&&(!validSmtpHost($smtpHost)||$smtpPort<1||$smtpPort>65535||!in_array($smtpSecurity,['tls','ssl'],true)))$error=tr('Bitte SMTP-Server, Port und Verschlüsselung prüfen.');
        else{
            try{
                $pdo=new PDO('mysql:host='.$host.';dbname='.$dbname.';charset=utf8mb4',$dbuser,$dbpass,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_TIMEOUT=>5]);
                $pdo->exec("CREATE TABLE IF NOT EXISTS workshop(id TINYINT UNSIGNED PRIMARY KEY,title VARCHAR(120) NOT NULL,claim VARCHAR(120) NOT NULL DEFAULT 'Just Vinyl.',description VARCHAR(1000) NOT NULL DEFAULT '',venue VARCHAR(160) NOT NULL DEFAULT '',venue_url VARCHAR(500) NOT NULL DEFAULT '',venue_site_url VARCHAR(500) NOT NULL DEFAULT '',workshop_date DATE NOT NULL,start_time TIME NOT NULL,slot_count SMALLINT UNSIGNED NOT NULL,duration_minutes SMALLINT UNSIGNED NOT NULL,break_minutes SMALLINT UNSIGNED NOT NULL DEFAULT 0,booking_mode VARCHAR(10) NOT NULL DEFAULT 'slots',updated_at DATETIME NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
                $pdo->exec("CREATE TABLE IF NOT EXISTS bookings(id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,workshop_id TINYINT UNSIGNED NOT NULL DEFAULT 1,dj_name VARCHAR(48) NOT NULL,dj_name_norm VARCHAR(96) NOT NULL,slot_start DATETIME NULL,manage_hash CHAR(64) NOT NULL,created_at DATETIME NOT NULL,UNIQUE KEY uq_booking_slot(workshop_id,slot_start),UNIQUE KEY uq_booking_name(workshop_id,dj_name_norm),UNIQUE KEY uq_manage_hash(manage_hash),CONSTRAINT fk_booking_workshop FOREIGN KEY(workshop_id) REFERENCES workshop(id) ON DELETE CASCADE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
                $pdo->exec("CREATE TABLE IF NOT EXISTS admin_access_stats(access_day DATE PRIMARY KEY,success_count INT UNSIGNED NOT NULL DEFAULT 0,failure_count INT UNSIGNED NOT NULL DEFAULT 0) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
                $pdo->exec("CREATE TABLE IF NOT EXISTS admin_rate_limits(ip_hash CHAR(64) NOT NULL,attempted_at DATETIME NOT NULL,KEY ix_rate_ip_time(ip_hash,attempted_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
                $stmt=$pdo->prepare('INSERT INTO workshop(id,title,description,venue,venue_url,venue_site_url,workshop_date,start_time,slot_count,duration_minutes,break_minutes,updated_at) VALUES(1,?,?,?,?,?,?,?,?,?,?,NOW()) ON DUPLICATE KEY UPDATE title=VALUES(title),description=VALUES(description),venue=VALUES(venue),venue_url=VALUES(venue_url),venue_site_url=VALUES(venue_site_url),workshop_date=VALUES(workshop_date),start_time=VALUES(start_time),slot_count=VALUES(slot_count),duration_minutes=VALUES(duration_minutes),break_minutes=VALUES(break_minutes),updated_at=NOW()');
                $stmt->execute([$title,$description,$venue,$venueUrl,$venueSiteUrl,$date,$start.':00',$count,$duration,$break]);
                $config=[
                    'db_host'=>$host,'db_name'=>$dbname,'db_user'=>$dbuser,'db_pass'=>$dbpass,
                    'admin_hash'=>password_hash($adminPass,PASSWORD_DEFAULT),
                    'app_key'=>bin2hex(random_bytes(32)),
                    'purge_key'=>bin2hex(random_bytes(32)),
                    'base_url'=>rtrim($base,'/'),'timezone'=>$timezone,'schema_version'=>3,'locale'=>'de',
                    'privacy_name'=>$privacyName,'privacy_contact'=>$privacyContact,
                    'mail'=>['method'=>$method,'from_email'=>$from,'from_name'=>$fromName?:$title,'smtp_host'=>$smtpHost,'smtp_port'=>$smtpPort,'smtp_security'=>$smtpSecurity,'smtp_user'=>$smtpUser,'smtp_pass'=>$smtpPass],
                ];
                $php="<?php\nreturn ".var_export($config,true).";\n";
                $tmp=__DIR__.'/.config-'.bin2hex(random_bytes(8)).'.tmp';
                if(file_put_contents($tmp,$php,LOCK_EX)===false||!rename($tmp,__DIR__.'/config.php'))throw new RuntimeException(tr('Konfiguration konnte nicht gespeichert werden.'));
                @chmod(__DIR__.'/config.php',0600);
                $done=true;
                $cronUrl=rtrim($base,'/').'/cron.php?key='.$config['purge_key'];
            }catch(Throwable $e){$error=tr('Einrichtung fehlgeschlagen. Prüfe Datenbank, Schreibrechte und Hosting-Erweiterungen.');}
        }
    }
}
?>
<!doctype html><html lang="<?=h(appLocale())?>" data-confirm-fallback="<?=th('Fortfahren?')?>"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?=th('Setup · Deckzeit')?></title><link rel="stylesheet" href="assets/app.css"></head><body>
<main class="wrap setup-wrap">
<header class="topbar"><a class="brand" href="index.php"><span class="brandmark">D</span><span><?=th('DECKZEIT')?><small><?=th('WORKSHOP SERIES')?></small></span></a><span class="status"><?=th('ERSTINSTALLATION')?></span></header>
<?php if($done): ?>
<section class="panel"><p class="eyebrow"><?=th('EINRICHTUNG ABGESCHLOSSEN')?></p><h1><?=th('Die Anmeldung ist startklar.')?></h1><p><?=th('Bewahre diese Cronjob-URL vertraulich auf und richte sie täglich im KAS ein. Sie wird später nicht erneut angezeigt.')?></p><div class="field"><label for="f-cron_url"><?=th('Cronjob-URL')?></label><textarea id="f-cron_url" rows="3" readonly><?=esc($cronUrl)?></textarea></div><p class="hint"><?=th('Setze danach die Schreibrechte für config.php herunter. Der Setup-Assistent ist gesperrt.')?></p><a class="button" href="admin.php"><?=th('Zum Adminbereich')?></a></section>
<?php else: ?>
<section class="intro"><p class="eyebrow"><?=th('DJ WORKSHOP SUBSCRIBER · SETUP')?></p><h1><?=th('Einmal einrichten,')?><br><em><?=th('dann auflegen.')?></em></h1><p><?=th('Verbindungsdaten werden auf dem Server in config.php gespeichert. Die Datei ist durch .htaccess gegen direkten Webzugriff geschützt.')?></p></section>
<?php if($error!==''):?><div class="notice error" role="alert"><?=esc($error)?></div><?php endif;?>
<form method="post" class="panel form-panel" autocomplete="off">
<input type="hidden" name="csrf" value="<?=esc((string)$_SESSION['csrf'])?>">
<h2><?=th('MariaDB')?></h2><div class="form-grid">
<div class="field"><label for="f-db_host"><?=th('Host')?></label><input id="f-db_host" name="db_host" value="<?=esc((string)($_POST['db_host']??'localhost'))?>" required></div>
<div class="field"><label for="f-db_name"><?=th('Datenbankname')?></label><input id="f-db_name" name="db_name" value="<?=esc((string)($_POST['db_name']??''))?>" required></div>
<div class="field"><label for="f-db_user"><?=th('Benutzername')?></label><input id="f-db_user" name="db_user" value="<?=esc((string)($_POST['db_user']??''))?>" required></div>
<div class="field"><label for="f-db_pass"><?=th('Datenbank-Passwort')?></label><input id="f-db_pass" type="password" name="db_pass" required></div></div>
<h2><?=th('Workshop')?></h2><div class="form-grid"><div class="field full"><label for="f-base_url"><?=th('Öffentliche HTTPS-Adresse dieser App')?></label><input id="f-base_url" type="url" name="base_url" value="<?=esc((string)($_POST['base_url']??''))?>" placeholder="<?=th('https://example.org/dj-workshop')?>" required><span class="hint"><?=th('Ohne abschließenden Schrägstrich; wird für Magic Links und Cronjob verwendet.')?></span></div>
<div class="field"><label for="f-title"><?=th('Titel')?></label><input id="f-title" name="title" maxlength="120" value="<?=esc((string)($_POST['title']??'Deckzeit DJ Workshop'))?>" required></div>
<div class="field"><label for="f-venue"><?=th('Ort')?></label><input id="f-venue" name="venue" maxlength="160" value="<?=esc((string)($_POST['venue']??''))?>"></div>
<div class="field"><label for="f-venue_url"><?=th('Kartenlink (optional)')?></label><input id="f-venue_url" type="url" name="venue_url" value="<?=esc((string)($_POST['venue_url']??''))?>"></div>
<div class="field"><label for="f-venue_site_url"><?=th('Webseite des Ortes (optional)')?></label><input id="f-venue_site_url" type="url" name="venue_site_url" value="<?=esc((string)($_POST['venue_site_url']??''))?>"></div>
<div class="field"><label for="f-workshop_date"><?=th('Datum')?></label><input id="f-workshop_date" type="date" name="workshop_date" value="<?=esc((string)($_POST['workshop_date']??date('Y-m-d',strtotime('+30 days'))))?>" required></div>
<div class="field"><label for="f-start_time"><?=th('Erster Slot')?></label><input id="f-start_time" type="time" name="start_time" value="<?=esc((string)($_POST['start_time']??'11:00'))?>" required></div>
<div class="field"><label for="f-timezone"><?=th('Zeitzone des Workshops')?></label><select id="f-timezone" name="timezone" required><?php $selectedTimezone=(string)($_POST['timezone']??DEFAULT_TIMEZONE);foreach(DateTimeZone::listIdentifiers() as $zone):?><option value="<?=esc($zone)?>" <?=$zone===$selectedTimezone?'selected':''?>><?=esc($zone)?></option><?php endforeach;?></select></div>
<div class="field"><label for="f-slot_count"><?=th('Anzahl Slots (max. 100)')?></label><input id="f-slot_count" type="number" min="1" max="100" name="slot_count" value="<?=esc((string)($_POST['slot_count']??8))?>" required></div>
<div class="field"><label for="f-duration"><?=th('Dauer je Slot (Min.)')?></label><input id="f-duration" type="number" min="10" max="180" step="5" name="duration" value="<?=esc((string)($_POST['duration']??30))?>" required></div>
<div class="field"><label for="f-break_minutes"><?=th('Pause zwischen Slots (Min.)')?></label><input id="f-break_minutes" type="number" min="0" max="60" step="5" name="break_minutes" value="<?=esc((string)($_POST['break_minutes']??0))?>" required></div>
<div class="field full"><label for="f-description"><?=th('Kurze Beschreibung')?></label><textarea id="f-description" name="description" rows="3" maxlength="1000"><?=esc((string)($_POST['description']??''))?></textarea></div></div>
<h2><?=th('Admin-Zugang')?></h2><div class="form-grid"><div class="field full"><label for="f-admin_pass"><?=th('Admin-Passwort (mind. 12 Zeichen)')?></label><input id="f-admin_pass" type="password" name="admin_pass" minlength="12" required autocomplete="new-password"></div></div>
<h2><?=th('E-Mail-Versand')?></h2><p class="hint"><?=th('Standard ist SMTP. Eine E-Mail-Adresse für Buchungsbestätigungen wird nach dem Versand nicht gespeichert.')?></p><div class="form-grid">
<div class="field"><label for="f-mail_method"><?=th('Versandart')?></label><select id="f-mail_method" name="mail_method"><option value="smtp"><?=th('SMTP')?></option><option value="mail"><?=th('PHP mail()')?></option></select></div>
<div class="field"><label for="f-from_email"><?=th('Absender-E-Mail')?></label><input id="f-from_email" type="email" name="from_email" required></div>
<div class="field"><label for="f-from_name"><?=th('Absendername')?></label><input id="f-from_name" name="from_name" maxlength="120"></div>
<div class="field"><label for="f-smtp_host"><?=th('SMTP-Server')?></label><input id="f-smtp_host" name="smtp_host" value="<?=esc((string)($_POST['smtp_host']??''))?>" placeholder="<?=th('KAS-Login.kasserver.com')?>"><span class="hint"><?=th('Bei ALL-INKL: KAS-Login.kasserver.com')?></span></div>
<div class="field"><label for="f-smtp_port"><?=th('SMTP-Port')?></label><input id="f-smtp_port" type="number" name="smtp_port" value="<?=esc((string)($_POST['smtp_port']??587))?>"></div>
<div class="field"><label for="f-smtp_security"><?=th('Verschlüsselung')?></label><select id="f-smtp_security" name="smtp_security"><option value="tls"><?=th('STARTTLS')?></option><option value="ssl"><?=th('SSL/TLS')?></option></select></div>
<div class="field"><label for="f-smtp_user"><?=th('SMTP-Benutzer')?></label><input id="f-smtp_user" name="smtp_user"></div>
<div class="field"><label for="f-smtp_pass"><?=th('SMTP-Passwort')?></label><input id="f-smtp_pass" type="password" name="smtp_pass" autocomplete="new-password"></div></div>
<h2><?=th('Datenschutzhinweis')?></h2><div class="form-grid">
<div class="field"><label for="f-privacy_name"><?=th('Verantwortliche Person / Organisation')?></label><input id="f-privacy_name" name="privacy_name" maxlength="160" value="<?=esc((string)($_POST['privacy_name']??''))?>"></div>
<div class="field"><label for="f-privacy_contact"><?=th('Kontakt für Datenschutzanfragen')?></label><input id="f-privacy_contact" name="privacy_contact" maxlength="200" value="<?=esc((string)($_POST['privacy_contact']??''))?>"></div></div>
<div class="form-actions"><span class="hint"><?=th('Vor dem Livegang Betreiberangaben vervollständigen und Cronjob einrichten.')?></span><button class="button" type="submit"><?=th('Einrichtung speichern')?></button></div>
</form>
<?php endif; ?>
<footer class="footer"><span><?=th('DECKZEIT · DATENARM ENTWORFEN')?></span><span><?=th('PHP 8.2+ / MARIADB')?></span></footer>
</main></body></html>
