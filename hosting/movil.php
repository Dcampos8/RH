<?php
require __DIR__.'/cloud.php';
session_name('RHMOBILE');
ini_set('session.use_strict_mode','1');
session_start(['cookie_secure'=>true,'cookie_httponly'=>true,'cookie_samesite'=>'Lax']);
require __DIR__.'/controller.php';
