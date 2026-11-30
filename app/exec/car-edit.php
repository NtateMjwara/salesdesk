<?php
/**
 * SalesDesk — Edit a car (sales exec): the exec's own address for the shared Edit car page.
 * app/dealer/car-edit.php detects the exec role, checks the exec is verified, and only lets them
 * edit cars they listed. Same pattern as app/exec/car-upload.php.
 */
require_once dirname(__DIR__) . '/dealer/car-edit.php';
