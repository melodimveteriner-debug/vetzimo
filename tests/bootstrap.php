<?php
declare(strict_types=1);
// Testler için tüm sunucu sınıflarını yükler (index.php ile aynı sınıf kümesi).
foreach (glob(__DIR__.'/../src/*.php') as $file) require_once $file;
// Yasal SMS saatleri (09:00-20:00 / 08:30-21:00) gerçek saate bağlıdır; saatten bağımsız davranışı ölçen testler her saatte
// aynı sonucu versin diye kapatılır. Kuralın kendisi tests/sms-spam-guard.php içinde sabit zamanlarla ayrıca sınanır.
\VetNet\Cpanel\SmsCompliance::$enforceHours = false;
