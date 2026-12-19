<?php

// The power cut message for the kiosk's booth pages (FSD FR-16b.17), polled every second
// by booth-power.js. Only what the message needs; no session, no login.

require_once '../../lib/boot.php';

use Photobooth\Booth\Mode\LaptopMode;
use Photobooth\Booth\Mode\PowerCut;

header('Content-Type: application/json');
header('Cache-Control: no-store');
session_write_close();
echo json_encode(PowerCut::forScreen(PowerCut::read(), LaptopMode::current(), time()));
