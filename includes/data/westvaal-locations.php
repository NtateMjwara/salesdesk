<?php
/**
 * SalesDesk — Westvaal Motor Group branch addresses, keyed by NetDirector location id (the same 40-hex id as
 * westvaal_stock.branch_hash). Read from www.westvaal.co.za/contact-us/ on 30 Nov 2026 and tidied (the site puts the
 * town and province in shifting fields). Used by includes/westvaal_branches.php to give the Westvaal dealerships
 * their addresses. 'checked' lists fields filled in or corrected by hand where the site left them out or had them wrong.
 * Westvaal's phone numbers are deliberately left out: enquiries come through the broker's desk.
 */

declare(strict_types=1);

return [
    '314cd980e1d2e136c99325d1759df47a5398cbf0' => ['name' => 'Westvaal Barberton', 'street' => '82 De Villiers Street', 'suburb' => null, 'city' => 'Barberton', 'province' => 'Mpumalanga', 'postal' => '1300'],
    '25d851bbe27e41fa3f2134971fa541d5190579e6' => ['name' => 'Westvaal Brits', 'street' => '20 Van Deventer Street', 'suburb' => null, 'city' => 'Brits', 'province' => 'North West', 'postal' => '0250'],
    '02d085dde057f0bf65d3c198b4c76558f9889864' => ['name' => 'Westvaal Foton Worcester', 'street' => '45 High Street', 'suburb' => null, 'city' => 'Worcester', 'province' => 'Western Cape', 'postal' => '6850'],
    'e4aae892faba6f192c912990faf157cbb1cb169d' => ['name' => 'Westvaal Jaffe\'s Ford', 'street' => '45 High Street', 'suburb' => 'Worcester Central', 'city' => 'Worcester', 'province' => 'Western Cape', 'postal' => '6850', 'checked' => ['province']],
    'c115c2c2bc7afdfccbaf25cfb11cc94903a964bf' => ['name' => 'Westvaal Klerksdorp', 'street' => 'Platan Avenue', 'suburb' => null, 'city' => 'Klerksdorp', 'province' => 'North West', 'postal' => '2750'],
    '8cccbbda20ed07d56b1984645b389538cf73b8e8' => ['name' => 'Westvaal Lichtenburg', 'street' => '124 Dr Nelson Mandela Drive', 'suburb' => null, 'city' => 'Lichtenburg', 'province' => 'North West', 'postal' => '2740', 'checked' => ['postal']],
    'b572abdc64018b034e4156a6c28882f9aae0c4e2' => ['name' => 'Westvaal Mahikeng', 'street' => '4068 Newton Street', 'suburb' => 'Industrial Site', 'city' => 'Mahikeng', 'province' => 'North West', 'postal' => '2745'],
    'df2dccb0415fe6862f250572756053e46edb99be' => ['name' => 'Westvaal Mashishing', 'street' => '27 Viljoen Street', 'suburb' => null, 'city' => 'Lydenburg', 'province' => 'Mpumalanga', 'postal' => '1120'],
    'afce7d7f32adbce0fe2613959d5125c13b869369' => ['name' => 'Westvaal Menlyn', 'street' => '291 January Masilela Drive', 'suburb' => 'Waterkloof Glen', 'city' => 'Pretoria', 'province' => 'Gauteng', 'postal' => '0181'],
    'bf120b83890ae062d9c8809297730bdfe1b72579' => ['name' => 'Westvaal Mokopane', 'street' => '5 Thabo Mbeki Street', 'suburb' => null, 'city' => 'Mokopane', 'province' => 'Limpopo', 'postal' => '0600'],
    '7f921584c3b427fadf322ff99185b2ad6bb68681' => ['name' => 'Westvaal Nelspruit', 'street' => '1A Emnotweni Avenue', 'suburb' => 'Riverside Park', 'city' => 'Mbombela', 'province' => 'Mpumalanga', 'postal' => '1200'],
    '4aa41e86e2cba6431a32168b900cfd4e3e346196' => ['name' => 'Westvaal Numbi Ford - Hazyview', 'street' => 'R40', 'suburb' => null, 'city' => 'Hazyview', 'province' => 'Mpumalanga', 'postal' => '1242'],
    '3f7f728f39929a995f49aedfc269bce586c4c646' => ['name' => 'Westvaal Numbi Ford - White River', 'street' => 'R40, White River Crossing Centre', 'suburb' => null, 'city' => 'White River', 'province' => 'Mpumalanga', 'postal' => '1240'],
    '3c96b40b7a8f5929b612ab832897fe10c857fc0a' => ['name' => 'Westvaal Numbi Foton - White River', 'street' => 'R40, White River Crossing Centre', 'suburb' => null, 'city' => 'White River', 'province' => 'Mpumalanga', 'postal' => '1240'],
    'f302b03b9ada81a73d191af97cbf176026ce568e' => ['name' => 'Westvaal Paarl', 'street' => '225 Main Road', 'suburb' => 'Hoog-En-Droog', 'city' => 'Paarl', 'province' => 'Western Cape', 'postal' => '7646'],
    '94bab2196ed4cd6b0f989711c6b1c3b341c81f04' => ['name' => 'Westvaal Polokwane Foton', 'street' => '86 Landdros Mare Street', 'suburb' => null, 'city' => 'Polokwane', 'province' => 'Limpopo', 'postal' => '0699', 'checked' => ['province']],
    '5979294a91e4db2c540d2a6c1024040190c2b94d' => ['name' => 'Westvaal Polokwane', 'street' => 'Corner R101 & Marshall Street', 'suburb' => null, 'city' => 'Polokwane', 'province' => 'Limpopo', 'postal' => '0699'],
    '40dc269660f6b01296f1cb24a9b538aced2f1830' => ['name' => 'Westvaal Potchefstroom', 'street' => '23 Nelson Mandela Drive', 'suburb' => null, 'city' => 'Potchefstroom', 'province' => 'North West', 'postal' => '2531'],
    '2dcd83b2a7e3152414dc339b423906097bc1840f' => ['name' => 'Westvaal Rustenburg', 'street' => 'Corner R24 & Line Road', 'suburb' => 'Waterfall East', 'city' => 'Rustenburg', 'province' => 'North West', 'postal' => '0299'],
    '584da76e10d9571692c529f21e967ebed4d54dea' => ['name' => 'Westvaal Suzuki Rustenburg', 'street' => '111 Kloof Road, Greystone Crossing', 'suburb' => null, 'city' => 'Rustenburg', 'province' => 'North West', 'postal' => '0299', 'checked' => ['province', 'postal']],
    '5eef16e07e65f5d2cd985ecdd65ea0682e574d49' => ['name' => 'Westvaal Secunda Foton', 'street' => 'Corner Nelson Mandela Drive & PDP Kruger Street', 'suburb' => null, 'city' => 'Secunda', 'province' => 'Mpumalanga', 'postal' => '2302'],
    'd4b6d322b67d97a4f85c157f560b94b98e10e26c' => ['name' => 'Westvaal Secunda', 'street' => 'Corner Nelson Mandela Drive & PDP Kruger Street', 'suburb' => null, 'city' => 'Secunda', 'province' => 'Mpumalanga', 'postal' => '2302'],
    'd553037f77caedd9c37389f5b06f58eefa003b79' => ['name' => 'Westvaal Steelpoort', 'street' => 'Shop No 19, Rhodium Avenue', 'suburb' => null, 'city' => 'Steelpoort', 'province' => 'Limpopo', 'postal' => '1133'],
    '311cb8202c7451d652ba37a22759a0eed0ba6671' => ['name' => 'Westvaal Somerset West', 'street' => '47 Mynhardt Street', 'suburb' => null, 'city' => 'Somerset West', 'province' => 'Western Cape', 'postal' => '7130'],
    '0ce2547bc03f50b6d25756bb0e0478c0d61cb7cb' => ['name' => 'Westvaal Somerset West Foton', 'street' => '4 Victoria Street', 'suburb' => null, 'city' => 'Somerset West', 'province' => 'Western Cape', 'postal' => '7140'],
    '14505ada7fd8a43f4211e74dda4e8ef8e3be6712' => ['name' => 'Westvaal Somerset West Pre-Owned', 'street' => '4 Victoria Street', 'suburb' => null, 'city' => 'Somerset West', 'province' => 'Western Cape', 'postal' => '7130', 'checked' => ['province']],
    '64e3693f40126b07c17739dd918a51dd76d2ae2c' => ['name' => 'Westvaal Trucks Klerksdorp', 'street' => 'Corner N12 & Platan Avenue', 'suburb' => null, 'city' => 'Klerksdorp', 'province' => 'North West', 'postal' => '2750'],
    'd3ab43e3a8e4f0c5df17b77c4f669c6220e13d9c' => ['name' => 'Westvaal Trucks Nelspruit', 'street' => '1A Emnotweni Avenue', 'suburb' => 'Riverside Park', 'city' => 'Mbombela', 'province' => 'Mpumalanga', 'postal' => '1200'],
    'cd394694047c58a1c23d779354b37fc4e0ab2681' => ['name' => 'Westvaal Trucks Polokwane', 'street' => 'Corner R101 & Marshall Street', 'suburb' => null, 'city' => 'Polokwane', 'province' => 'Limpopo', 'postal' => '0699'],
    '6e5c2489f2cce98942cb6e2d899459c261785a95' => ['name' => 'Westvaal Trucks Rustenburg', 'street' => 'Corner R24 & Line Road', 'suburb' => 'Waterfall East', 'city' => 'Rustenburg', 'province' => 'North West', 'postal' => '0299'],
    'd5f30b9e240673bcdb27724e3d501a6887cdc705' => ['name' => 'Westvaal VW Burgersfort', 'street' => 'Stand 2556, Dirk Winterbach Street, R37', 'suburb' => null, 'city' => 'Burgersfort', 'province' => 'Limpopo', 'postal' => '1150'],
    'ff66930338812178cb868a44da6e7fe501c315df' => ['name' => 'Westvaal VW Hazyview', 'street' => 'Main Road, R40', 'suburb' => null, 'city' => 'Hazyview', 'province' => 'Mpumalanga', 'postal' => '1242', 'checked' => ['province']],
    'd5721ee4fe20b6e46c451a4d1c84692f4f644784' => ['name' => 'Westvaal VW Lichtenburg', 'street' => '77 Nelson Mandela Drive', 'suburb' => null, 'city' => 'Lichtenburg', 'province' => 'North West', 'postal' => '2740'],
    '492d116c72fbb4596522e5c580d078d3d6e86bfa' => ['name' => 'Westvaal VW Mashishing', 'street' => '34 Kerk Street', 'suburb' => null, 'city' => 'Lydenburg', 'province' => 'Mpumalanga', 'postal' => '1120', 'checked' => ['province']],
    '9f9f3ca319b0492e4d2a0868b8eef8523735aa17' => ['name' => 'Westvaal VW Mahikeng', 'street' => '4068 Newton Street', 'suburb' => 'Industrial Sites', 'city' => 'Mahikeng', 'province' => 'North West', 'postal' => '2745'],
    '0f9e88636bb1723aaf5c810bbf7c8ad3e7640089' => ['name' => 'Westvaal VW Mbombela', 'street' => '6 Naaldekoker Crescent', 'suburb' => 'Riverside Ext 24', 'city' => 'Mbombela', 'province' => 'Mpumalanga', 'postal' => '1201', 'checked' => ['province']],
    '2d1734839f6c445eac6cc0216d6bae9dd4ff4711' => ['name' => 'Westvaal VW White River', 'street' => 'Corner 10B Kiepersol & Hazyview Street', 'suburb' => null, 'city' => 'White River', 'province' => 'Mpumalanga', 'postal' => '1240', 'checked' => ['postal']],
    '2d264a2da04f9b2c13c6dadcce75a14250f2f16e' => ['name' => 'Westvaal Welkom', 'street' => '174 Jan Hofmeyer Road', 'suburb' => 'Industrial Area', 'city' => 'Welkom', 'province' => 'Free State', 'postal' => '9640'],
    'bcf12be170b251d9835bc4cbcdafa664ee170037' => ['name' => 'Westvaal White River', 'street' => '6 Chief Mgiyeni Khumalo Drive', 'suburb' => null, 'city' => 'White River', 'province' => 'Mpumalanga', 'postal' => '1240'],
];
