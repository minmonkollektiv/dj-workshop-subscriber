<?php
declare(strict_types=1);
require __DIR__.'/lib.php';
const DJWS_ADMIN=true; // lets admin.php include its parts in inc/

function saveAppConfig(array $changes):void{
    global $config;
    $next=array_replace_recursive($config,$changes);
    $tmp=__DIR__.'/.config-'.bin2hex(random_bytes(8)).'.tmp';
    $text="<?php\nreturn ".var_export($next,true).";\n";
    if(file_put_contents($tmp,$text,LOCK_EX)===false||!rename($tmp,__DIR__.'/config.php'))throw new RuntimeException(tr('Konfiguration konnte nicht gespeichert werden.'));
    @chmod(__DIR__.'/config.php',0600);$config=$next;
}
// Actions of the Workshop-Tag page stay usable while the workshop runs. Every other action belongs to the
// Einstellungen and is locked then unless unlocked for the session, so a new settings action is locked by default.
const DAY_ACTIONS=['update_booking','delete_booking','add_lottery_entry','redraw_next','reissue_token','reset_bookings','save_live_visuals','unlock_settings'];
function settingsLocked(array $event):bool{return adminLoggedIn()&&empty($_SESSION['settings_unlocked'])&&workshopRunning($event,currentTime());}
$pdo=db();$error='';$notice=takeFlash();
if(adminLoggedIn()&&!schemaIsCurrent()){
    // One-time upgrade of older installs; runs only for the logged-in admin, never on public requests.
    try{migrateSchema($pdo);}catch(Throwable $e){$error=tr('Datenbank-Update fehlgeschlagen. Der Datenbanknutzer braucht einmalig ALTER-Rechte für die Tabelle workshop.');}
    if($error===''){try{saveAppConfig(['schema_version'=>SCHEMA_VERSION]);}catch(Throwable $e){/* Migration is idempotent and is retried on the next admin visit. */}}
}
if($_SERVER['REQUEST_METHOD']==='POST')require __DIR__.'/inc/admin-actions.php';
$event=pageWorkshop();
$now=currentTime();
$lottery=isLottery($event);
$bookings=$pdo->query('SELECT * FROM bookings ORDER BY slot_start IS NULL,slot_start,id')->fetchAll();
$lotto=$lottery?lotterySummary($event,$bookings,$now):null;
$scheduleLocked=lotteryScheduleFixed($event,$bookings);
$slots=slotStarts($event);
$schedulePlan=$_SESSION['schedule_plan']??null;$planEvent=null;$planSlots=[];$affectedBookings=[];$occupiedPlan=[];
if(is_array($schedulePlan)){$planEvent=$event;foreach($schedulePlan as $k=>$v)$planEvent[$k]=$v;$planSlots=slotStarts($planEvent);foreach($bookings as $b){if($b['slot_start']===null)continue;if(!in_array($b['slot_start'],$planSlots,true))$affectedBookings[]=$b;else $occupiedPlan[$b['slot_start']]=true;}}
// Two pages: "Workshop-Tag" (participants, live view) and "Einstellungen". While the workshop runs,
// the admin opens on Workshop-Tag and the settings are read-only until unlocked for the session.
$view=(string)($_GET['view']??'');
if(!in_array($view,['day','settings'],true))$view=workshopRunning($event,$now)?'day':'settings';
$settingsLocked=settingsLocked($event);
$stats=[];
if($view==='settings'&&adminLoggedIn()){$statStmt=$pdo->prepare('SELECT access_day,success_count,failure_count FROM admin_access_stats WHERE access_day>=? ORDER BY access_day DESC');$statStmt->execute([adminStatsStartDate()]);$stats=$statStmt->fetchAll();}
$flashNotice=$notice;
if(!$flashNotice)$flashNotice=takeFlash();
?>
<!doctype html><html lang="<?=h(appLocale())?>" data-confirm-fallback="<?=th('Fortfahren?')?>"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="theme-color" content="#101210"><title><?=th('Admin ·')?> <?=h($event['title'])?></title><link rel="stylesheet" href="assets/app.css"></head><body>
<main class="wrap admin-wrap">
<header class="topbar"><a class="brand" href="index.php"><span class="brandmark"><?=th('D')?></span><span><?=h(strtoupper($event['title']))?><small><?=th('ADMIN')?></small></span></a><?php if(adminLoggedIn()):?><form method="post"><input type="hidden" name="action" value="logout"><?=csrfField()?><button class="button logout-button" type="submit"><?=th('Abmelden')?></button></form><?php else:?><a class="admin-link" href="index.php"><?=th('Zur Anmeldung ↗')?></a><?php endif;?></header>
<?php if(!adminLoggedIn()):?>
<section class="login-panel panel"><p class="eyebrow"><?=th('ADMIN-BEREICH')?></p><h1><?=th('Anmeldung')?></h1><?php if($error!==''):?><div class="notice error" role="alert"><?=h(tr($error))?></div><?php endif;?><form method="post" class="form-grid"><input type="hidden" name="action" value="login"><?=csrfField()?><div class="field full"><label for="password"><?=th('Admin-Passwort')?></label><input id="password" name="password" type="password" autocomplete="current-password" required></div><div class="full form-actions"><span class="hint"><?=th('Der Zugang ist gegen haeufige Fehlversuche begrenzt.')?></span><button class="button" type="submit"><?=th('Anmelden')?></button></div></form></section>
<?php else:?>
<nav class="admin-tabs"><a href="admin.php?view=day"<?=$view==='day'?' class="is-active" aria-current="page"':''?>><?=th('Workshop-Tag')?></a><a href="admin.php?view=settings"<?=$view==='settings'?' class="is-active" aria-current="page"':''?>><?=th('Einstellungen')?><?=$settingsLocked?' · '.th('gesperrt'):''?></a></nav>
<nav class="admin-nav"><?php if($view==='day'):?><a href="#bookings"><?=th('Teilnehmer')?></a><a href="#live"><?=th('Live-Anzeige')?></a><?php else:?><a href="#workshop"><?=th('Workshop')?></a><a href="#privacy"><?=th('Datenschutz')?></a><a href="#stats"><?=th('Zugriffsstatistik')?></a><a href="#mail"><?=th('E-Mail')?></a><a href="#account"><?=th('Zugang')?></a><?php endif;?></nav>
<?php if($flashNotice):?><div class="notice <?=h($flashNotice['kind'])?>" role="<?=$flashNotice['kind']==='error'?'alert':'status'?>"><?=nl2br(h($flashNotice['message']))?></div><?php endif;?><?php if($error!==''):?><div class="notice error" role="alert"><?=h(tr($error))?></div><?php endif;?>
<?php require __DIR__.($view==='day'?'/inc/admin-day.php':'/inc/admin-settings.php');?>
<?php endif;?>
<footer class="footer"><a href="privacy.php"><?=th('Datenschutzhinweis')?></a><span><?=th('DECKZEIT · ADMIN')?></span><a href="index.php"><?=th('Zur öffentlichen Seite')?></a></footer>
</main><script defer src="assets/app.js"></script></body></html>
