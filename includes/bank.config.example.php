<?php
/**
 * SalesDesk's own bank account, built in: copy to includes/bank.config.php on the server and fill it in.
 * Never commit the real file. A superadmin can change the account in Admin → Payments → Banking details; what's saved
 * there is used instead of this file.
 */
return [
    'bank'    => 'Bank name',
    'holder'  => 'Company (Pty) Ltd',
    'account' => '0000000000',
    'branch'  => '000000',
    'type'    => 'Business account',
    'swift'   => '',
];
