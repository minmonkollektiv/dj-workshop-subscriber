<?php
declare(strict_types=1);
const DJWS_NO_SESSION=true; // public, read-only: the file holds only workshop data, no booking details
require __DIR__.'/lib.php';
// Calendar file (.ics) for a slot, so participants get a reminder without the app storing any contact data.
$event=workshop();
$slot=(string)($_GET['slot']??'');
if(isLottery($event)||!in_array($slot,slotStarts($event),true)||isPastPurgeDate($event)){
    http_response_code(404);header('Content-Type: text/plain; charset=utf-8');exit(tr('Termin nicht gefunden.'));
}
header('Content-Type: text/calendar; charset=utf-8');
header('Content-Disposition: attachment; filename="dj-workshop-'.formatSlot($slot,'Y-m-d-Hi').'.ics"');
echo slotCalendar($event,$slot,appBaseUrl().'/index.php',currentTime());
