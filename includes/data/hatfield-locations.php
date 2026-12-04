<?php
/**
 * SalesDesk — Hatfield Motor Group dealership addresses, keyed by iX dealership id (hatfield_stock.client_id, the
 * "clientID" of Hatfield's stock service). Read from each dealership's contact page on www.hatfieldgroup.co.za on
 * 4 Dec 2026 (contact-<brand>-<place>, and <brand>-<place>-hmg for Mazda) and tidied into street / suburb / city /
 * postal code. 'checked' lists fields filled in or corrected by hand where the page left them out or had them wrong
 * (e.g. a postal code taken from a sister dealership at the same address). 'site' is the contact page it came from.
 *
 * Not here (no address on their contact page on 4 Dec 2026): OMODA JAECOO N1 City (104485), OMODA JAECOO Amanzimtoti
 * (44194), Jetour Menlyn (74405), Jetour Cape Gate (154818) and Jetour Silver Lakes (174864). Admin → Hatfield
 * dealerships lists them for a person to add. Provinces come from Hatfield's stock (each car names its province).
 * Phone numbers are deliberately left out: enquiries come through the broker's desk.
 */

declare(strict_types=1);

return [
    2514   => ['site' => 'contact-audi-braamfontein', 'street' => '51–55 Juta Street', 'suburb' => 'Braamfontein', 'city' => 'Johannesburg', 'postal' => '2001'],
    359    => ['site' => 'contact-audi-hatfield', 'street' => '1177 Pretorius Street', 'suburb' => 'Hatfield', 'city' => 'Pretoria', 'postal' => '0028'],
    8706   => ['site' => 'contact-audi-rivonia', 'street' => '65 Leeuwkop Road, corner Van Der Bijl', 'suburb' => 'Sunninghill', 'city' => 'Sandton', 'postal' => null, 'checked' => ['city']],
    9099   => ['site' => 'contact-audi-somerset-west', 'street' => 'Corner R44 & R102', 'suburb' => null, 'city' => 'Somerset West', 'postal' => '7130'],
    154842 => ['site' => 'contact-byd-braamfontein', 'street' => '51–55 Juta Street', 'suburb' => 'Braamfontein', 'city' => 'Johannesburg', 'postal' => '2017'],
    134616 => ['site' => 'contact-byd-east-rand', 'street' => 'Units 13 and 16, The Terminal Life and Style Centre, 191 Dr Vosloo Road', 'suburb' => 'Bartlett', 'city' => 'Boksburg', 'postal' => null],
    144707 => ['site' => 'contact-byd-menlyn', 'street' => 'Menlyn Motor City, 151 Garsfontein Road', 'suburb' => 'Menlyn', 'city' => 'Pretoria', 'postal' => '0102'],
    154843 => ['site' => 'contact-byd-midrand', 'street' => 'Corner New Road & 16th Road', 'suburb' => 'Randjiespark', 'city' => 'Midrand', 'postal' => '1685'],
    154841 => ['site' => 'contact-byd-rivonia', 'street' => '24 Witkoppen Road', 'suburb' => 'Paulshof', 'city' => 'Sandton', 'postal' => '2191'],
    134595 => ['site' => 'contact-byd-west-rand', 'street' => 'Corner Christiaan de Wet Road and Rooibok Street', 'suburb' => 'Allen’s Nek', 'city' => 'Roodepoort', 'postal' => '1709'],
    33820  => ['site' => 'contact-byd-woodmead', 'street' => 'Corner Woodmead Drive & Waterval Crescent', 'suburb' => 'Woodmead', 'city' => 'Sandton', 'postal' => '2191', 'checked' => ['postal']],
    33815  => ['site' => 'contact-chery-silver-lakes', 'street' => 'Corner Von Backstrom Boulevard & Solomon Mahlangu Drive', 'suburb' => 'Willow Acres', 'city' => 'Pretoria', 'postal' => '0054'],
    44197  => ['site' => 'contact-chery-waterfall', 'street' => '41 Ridge Road', 'suburb' => 'Vorna Valley Ext. 98', 'city' => 'Midrand', 'postal' => '1685'],
    11660  => ['site' => 'contact-ford-amanzimtoti', 'street' => '30 Arbour Road', 'suburb' => 'Umbogintwini', 'city' => 'Amanzimtoti', 'postal' => '4126'],
    9406   => ['site' => 'contact-ford-bryanston', 'street' => 'Corner Winnie Mandela Drive and Mattie Avenue', 'suburb' => 'Bryanston', 'city' => 'Sandton', 'postal' => '2196', 'checked' => ['suburb']],
    9782   => ['site' => 'contact-ford-fourways', 'street' => 'Corner Witkoppen and Douglas Roads', 'suburb' => 'Fourways', 'city' => 'Sandton', 'postal' => '2191'],
    12438  => ['site' => 'contact-ford-midrand', 'street' => '317 16th Road', 'suburb' => 'Halfway House', 'city' => 'Midrand', 'postal' => '1685', 'checked' => ['postal']],
    9390   => ['site' => 'contact-ford-sandton', 'street' => '24 Witkoppen Road', 'suburb' => 'Paulshof', 'city' => 'Sandton', 'postal' => '2191'],
    12135  => ['site' => 'contact-ford-woodmead', 'street' => 'Corner Woodmead Drive & Waterval Crescent', 'suburb' => 'Woodmead', 'city' => 'Sandton', 'postal' => '2191', 'checked' => ['street', 'city']],
    144662 => ['site' => 'contact-geely-hatfield', 'street' => '1166 Francis Baard Street', 'suburb' => 'Hatfield', 'city' => 'Pretoria', 'postal' => '0028'],
    144661 => ['site' => 'contact-geely-pinetown', 'street' => '122 Josiah Gumede Road', 'suburb' => null, 'city' => 'Pinetown', 'postal' => '3610'],
    144631 => ['site' => 'contact-geely-sandton', 'street' => 'Soho Centre, 183 Rivonia Road', 'suburb' => null, 'city' => 'Sandton', 'postal' => '2057'],
    10115  => ['site' => 'contact-gwm-haval-hatfield', 'street' => '1209 Burnett Street', 'suburb' => 'Hatfield', 'city' => 'Pretoria', 'postal' => '0081'],
    11974  => ['site' => 'contact-gwm-haval-menlyn', 'street' => '186 Corobay Avenue, corner Garsfontein Road', 'suburb' => 'Waterkloof Glen', 'city' => 'Pretoria', 'postal' => '0010'],
    10607  => ['site' => 'contact-gwm-haval-midrand', 'street' => 'Corner New & 16th Roads', 'suburb' => 'Randjespark', 'city' => 'Midrand', 'postal' => '1685'],
    10310  => ['site' => 'contact-gwm-haval-sandton', 'street' => '167 Rivonia Road', 'suburb' => 'Morningside', 'city' => 'Sandton', 'postal' => null, 'checked' => ['city']],
    815    => ['site' => 'contact-gwm-haval-woodmead', 'street' => 'Corner Woodmead Drive & Waterval Crescent', 'suburb' => 'Woodmead', 'city' => 'Sandton', 'postal' => '2191'],
    13543  => ['site' => 'contact-hatfield-omoda', 'street' => '1187 Francis Baard Street', 'suburb' => 'Hatfield', 'city' => 'Pretoria', 'postal' => '0028'],
    23787  => ['site' => 'contact-hatfield-omoda-fourways', 'street' => 'Corner Fourways Boulevard & Percy Street', 'suburb' => 'Fourways', 'city' => 'Sandton', 'postal' => '2191'],
    23788  => ['site' => 'contact-hatfield-omoda-richards-bay', 'street' => '23–25 Alumina Allee Street', 'suburb' => 'Alton', 'city' => 'Richards Bay', 'postal' => '3900'],
    124588 => ['site' => 'contact-hatfield-omoda-silver-lakes', 'street' => 'Unit 8, Willow Rock, corner Solomon Mahlangu Drive and Bendeman Boulevard', 'suburb' => 'Silver Lakes', 'city' => 'Pretoria', 'postal' => null, 'checked' => ['city']],
    154817 => ['site' => 'contact-hatfield-omoda-waterfall', 'street' => '41 Ridge Road', 'suburb' => 'Vorna Valley Ext. 98', 'city' => 'Midrand', 'postal' => '1685'],
    44168  => ['site' => 'contact-hatfield-omoda-woodmead', 'street' => 'Corner Woodmead Drive & Waterval Crescent', 'suburb' => 'Woodmead', 'city' => 'Sandton', 'postal' => '2191'],
    8681   => ['site' => 'contact-hatfield-vw-braamfontein', 'street' => '30 De Korte Street', 'suburb' => 'Braamfontein', 'city' => 'Johannesburg', 'postal' => '2017'],
    295    => ['site' => 'contact-hatfield-vw-bryanston', 'street' => 'Winnie Mandela Drive (William Nicol)', 'suburb' => 'Bryanston', 'city' => 'Sandton', 'postal' => '2194'],
    9627   => ['site' => 'contact-hatfield-vw-commercial', 'street' => '1188 Pretorius Street, corner Jan Shoba', 'suburb' => 'Hatfield', 'city' => 'Pretoria', 'postal' => null],
    13656  => ['site' => 'contact-hatfield-vw-melrose', 'street' => '101 Corlett Drive', 'suburb' => 'Birnam', 'city' => 'Johannesburg', 'postal' => '2196'],
    2743   => ['site' => 'contact-hatfield-vw-melrose-commercial', 'street' => '101 Corlett Drive', 'suburb' => 'Birnam', 'city' => 'Johannesburg', 'postal' => '2196'],
    13387  => ['site' => 'contact-hatfield-vw-northcliff', 'street' => '274 Beyer Naude Drive', 'suburb' => 'Northcliff', 'city' => 'Johannesburg', 'postal' => '2195'],
    8704   => ['site' => 'contact-hatfield-vw-pretoria', 'street' => '1188 Francis Baard Street', 'suburb' => 'Hatfield', 'city' => 'Pretoria', 'postal' => '0028'],
    13158  => ['site' => 'contact-hatfield-vw-rivonia', 'street' => '337 Rivonia Boulevard', 'suburb' => null, 'city' => 'Sandton', 'postal' => null],
    11662  => ['site' => 'contact-honda-pietermaritzburg', 'street' => '290 Boom Street', 'suburb' => null, 'city' => 'Pietermaritzburg', 'postal' => '3201'],
    154819 => ['site' => 'contact-icaur-hatfield', 'street' => 'Corner 1189 Pretorius & Jan Shoba Street', 'suburb' => 'Hatfield', 'city' => 'Pretoria', 'postal' => null, 'checked' => ['suburb']],
    184982 => ['site' => 'contact-icaur-silver-lakes', 'street' => 'Silver Oaks Crossing, 678 Willow Acres', 'suburb' => 'Silver Lakes', 'city' => 'Pretoria', 'postal' => null],
    9907   => ['site' => 'contact-isuzu-richards-bay', 'street' => '23/25 Alumina Allee Street', 'suburb' => 'Alton', 'city' => 'Richards Bay', 'postal' => '3900'],
    13629  => ['site' => 'contact-isuzu-woodmead', 'street' => 'Corner Woodmead Drive & Waterval Crescent', 'suburb' => 'Woodmead', 'city' => 'Sandton', 'postal' => '2191'],
    74406  => ['site' => 'contact-jetour-tygervalley', 'street' => 'Cobble Walk Centre, corner Legato Drive and Verdi Boulevard', 'suburb' => null, 'city' => 'Durbanville', 'postal' => '7550'],
    144727 => ['site' => 'contact-lepas-silver-lakes', 'street' => 'Silver Oaks Crossing, 678 Willow Acres Ext 13 & 14', 'suburb' => 'Silver Lakes', 'city' => 'Pretoria', 'postal' => '0081'],
    144729 => ['site' => 'contact-lepas-waterfall', 'street' => '41 Ridge Road', 'suburb' => 'Vorna Valley Ext. 98', 'city' => 'Midrand', 'postal' => '1685'],
    13383  => ['site' => 'contact-mahindra-amanzimtoti', 'street' => '30 Arbour Road', 'suburb' => null, 'city' => 'Amanzimtoti', 'postal' => '4126'],
    33984  => ['site' => 'contact-mahindra-fourways', 'street' => 'Corner Witkoppen and Douglas Roads', 'suburb' => 'Fourways', 'city' => 'Sandton', 'postal' => '2191'],
    1013   => ['site' => 'contact-mahindra-woodmead', 'street' => 'Corner Woodmead Drive & Waterval Crescent', 'suburb' => 'Woodmead', 'city' => 'Sandton', 'postal' => '2191'],
    74407  => ['site' => 'contact-mg-hatfield', 'street' => '1166 Francis Baard Street', 'suburb' => 'Hatfield', 'city' => 'Pretoria', 'postal' => '0028'],
    11849  => ['site' => 'contact-mg-midrand', 'street' => '317 16th Road', 'suburb' => 'Halfway House Estate', 'city' => 'Midrand', 'postal' => '1685'],
    44196  => ['site' => 'contact-mg-rivonia', 'street' => '24 Witkoppen Road', 'suburb' => 'Paulshof', 'city' => 'Sandton', 'postal' => '2191'],
    13133  => ['site' => 'contact-suzuki-fourways', 'street' => '1 Bradfield Drive', 'suburb' => 'Fourways', 'city' => 'Sandton', 'postal' => '2055'],
    11661  => ['site' => 'contact-suzuki-pmb', 'street' => '290 Boom Street', 'suburb' => null, 'city' => 'Pietermaritzburg', 'postal' => '3201'],
    44198  => ['site' => 'contact-suzuki-sandton', 'street' => '167 Rivonia Road', 'suburb' => 'Morningside', 'city' => 'Sandton', 'postal' => null, 'checked' => ['city']],
    12906  => ['site' => 'mazda-fourways-hmg', 'street' => 'Corner Fourways Boulevard & Percy Street', 'suburb' => 'Fourways', 'city' => 'Sandton', 'postal' => '2191'],
    12454  => ['site' => 'mazda-midrand-hmg', 'street' => '317 16th Road', 'suburb' => 'Halfway House Estate', 'city' => 'Midrand', 'postal' => '1685'],
    12964  => ['site' => 'mazda-pinetown-hmg', 'street' => '122 Josiah Gumede Road', 'suburb' => null, 'city' => 'Pinetown', 'postal' => '3610'],
    9762   => ['site' => 'mazda-woodmead-hmg', 'street' => 'Corner Woodmead Drive & Waterval Crescent', 'suburb' => 'Woodmead', 'city' => 'Sandton', 'postal' => '2191'],
];
