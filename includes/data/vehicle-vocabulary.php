<?php
/**
 * SalesDesk — the vehicle vocabulary (buyer experience phase 1, 30 Nov 2026).
 *
 * The one list of makes, models and body types that every importer, List a car, Edit car and the filters agree on.
 * Read by includes/vehicle_vocab.php; never query this file directly.
 *
 *   makes:      canonical name => ['aliases' => [...], 'models' => [canonical model => [aliases...]]]
 *               Aliases are other spellings seen in feeds and typing ("VW", "Merc"). Matching ignores case,
 *               accents, spaces, hyphens and dots, so "Mercedes Benz", "MERCEDES-BENZ" and "mercedesbenz"
 *               need no alias of their own.
 *               Models are matched on the start of the model text, longest first, so "Polo Vivo 1.4" becomes
 *               model "Polo Vivo" + variant "1.4" and never "Polo". A model not listed here is kept as typed
 *               and shows up in Admin → Vehicle names to map once.
 *   make_moves: a "make" that is really a model line of another make: written as that make, with the line
 *               put in front of the model ("Range Rover" + "Sport" → Land Rover "Range Rover Sport").
 *   model_codes: patterns for model codes (BMW "320i" → 3 Series, Mercedes "C200" → C-Class).
 *   body_types: canonical body type => aliases (the 12 List a car offers).
 *
 * Mappings added in Admin → Vehicle names live in the vehicle_name_aliases table (0033), not here.
 */
return [
    'makes' => [
        'Acura'         => ['aliases' => [], 'models' => []],
        'Alfa Romeo'    => ['aliases' => ['Alfa'], 'models' => [
            'Giulia' => [], 'Giulietta' => [], 'Stelvio' => [], 'Tonale' => [], 'MiTo' => [], 'Junior' => [],
        ]],
        'Aston Martin'  => ['aliases' => [], 'models' => ['DB11' => [], 'DBX' => [], 'Vantage' => [], 'DBS' => []]],
        'Audi'          => ['aliases' => [], 'models' => [
            'A1' => [], 'A3' => [], 'A4' => [], 'A5' => [], 'A6' => [], 'A7' => [], 'A8' => [],
            'Q2' => [], 'Q3' => [], 'Q5' => [], 'Q7' => [], 'Q8' => [], 'Q4 e-tron' => [], 'e-tron GT' => [], 'e-tron' => [],
            'RS3' => [], 'RS4' => [], 'RS5' => [], 'RS6' => [], 'RS Q8' => [], 'S3' => [], 'S4' => [], 'S5' => [], 'TT' => [], 'R8' => [],
        ]],
        'BAIC'          => ['aliases' => [], 'models' => ['Beijing X55' => ['X55'], 'B40' => [], 'D20' => []]],
        'Bentley'       => ['aliases' => [], 'models' => ['Bentayga' => [], 'Continental' => [], 'Flying Spur' => []]],
        'BMW'           => ['aliases' => [], 'models' => [
            '1 Series' => ['1-Series'], '2 Series' => ['2-Series'], '3 Series' => ['3-Series'], '4 Series' => ['4-Series'],
            '5 Series' => ['5-Series'], '7 Series' => ['7-Series'], '8 Series' => ['8-Series'],
            'X1' => [], 'X2' => [], 'X3' => [], 'X4' => [], 'X5' => [], 'X6' => [], 'X7' => [], 'XM' => [],
            'Z4' => [], 'M2' => [], 'M3' => [], 'M4' => [], 'M5' => [], 'M8' => [], 'i3' => [], 'i4' => [], 'i5' => [], 'i7' => [], 'iX1' => [], 'iX3' => [], 'iX' => [],
        ]],
        'BYD'           => ['aliases' => [], 'models' => ['Atto 3' => [], 'Dolphin' => [], 'Seal' => [], 'Sealion 6' => [], 'Shark 6' => []]],
        'Cadillac'      => ['aliases' => [], 'models' => []],
        'Changan'       => ['aliases' => [], 'models' => ['CS35 Plus' => ['CS35'], 'Uni-K' => [], 'Uni-T' => [], 'Hunter' => []]],
        'Chery'         => ['aliases' => [], 'models' => [
            'Tiggo 4 Pro' => ['Tiggo 4'], 'Tiggo 7 Pro' => ['Tiggo 7'], 'Tiggo 8 Pro' => ['Tiggo 8'], 'Tiggo Cross' => [],
        ]],
        'Chevrolet'     => ['aliases' => ['Chev', 'Chevy'], 'models' => [
            'Spark' => [], 'Aveo' => [], 'Sonic' => [], 'Cruze' => [], 'Trailblazer' => [], 'Captiva' => [],
            'Utility' => [], 'Corvette' => [], 'Camaro' => [], 'Lumina' => [],
        ]],
        'Chrysler'      => ['aliases' => [], 'models' => ['300C' => [], 'Grand Voyager' => []]],
        'Citroën'       => ['aliases' => [], 'models' => ['C3' => [], 'C3 Aircross' => [], 'C4' => [], 'C5 Aircross' => [], 'Berlingo' => []]],
        'Daihatsu'      => ['aliases' => [], 'models' => ['Sirion' => [], 'Terios' => [], 'Gran Max' => []]],
        'Datsun'        => ['aliases' => [], 'models' => ['GO' => [], 'GO+' => ['Go Plus']]],
        'Dodge'         => ['aliases' => [], 'models' => ['Journey' => [], 'Challenger' => [], 'Charger' => []]],
        'Ferrari'       => ['aliases' => [], 'models' => ['Roma' => [], 'Portofino' => [], '296' => [], 'SF90' => [], 'F8' => [], 'Purosangue' => []]],
        'Fiat'          => ['aliases' => [], 'models' => ['500' => [], '500X' => [], 'Panda' => [], 'Tipo' => [], 'Fiorino' => [], 'Doblo' => [], 'Ducato' => []]],
        'Ford'          => ['aliases' => [], 'models' => [
            'Ranger Raptor' => [], 'Ranger' => [], 'Everest' => [], 'EcoSport' => ['Eco Sport'], 'Figo' => [], 'Fiesta' => [],
            'Focus' => [], 'Kuga' => [], 'Puma' => [], 'Territory' => [], 'Mustang Mach-E' => [], 'Mustang' => [],
            'Tourneo Custom' => [], 'Tourneo Connect' => [], 'Tourneo' => [], 'Transit Custom' => [], 'Transit' => [], 'Bantam' => [],
        ]],
        'Foton'         => ['aliases' => [], 'models' => ['Tunland' => [], 'View' => []]],
        'Geely'         => ['aliases' => [], 'models' => ['Coolray' => [], 'Okavango' => [], 'Starray' => [], 'Emgrand' => []]],
        'Genesis'       => ['aliases' => [], 'models' => []],
        'GWM'           => ['aliases' => ['Great Wall', 'Great Wall Motors'], 'models' => [
            'P-Series' => ['P Series', 'PSeries', 'P Series Single Cab', 'P Series Double Cab'], 'Steed 5' => [], 'Steed 6' => [], 'Steed' => [],
            'Ora 03' => ['Ora'], 'Tank 300' => [], 'Tank 500' => [],
        ]],
        'Haval'         => ['aliases' => [], 'models' => ['Jolion' => [], 'H6 GT' => [], 'H6' => [], 'H2' => [], 'H9' => [], 'Dargo' => []]],
        'Honda'         => ['aliases' => [], 'models' => [
            'Amaze' => [], 'Ballade' => [], 'Brio' => [], 'Jazz' => [], 'Fit' => [], 'BR-V' => [], 'HR-V' => [], 'WR-V' => [],
            'CR-V' => [], 'ZR-V' => [], 'Civic Type R' => [], 'Civic' => [], 'Accord' => [],
        ]],
        'Hyundai'       => ['aliases' => [], 'models' => [
            'Grand i10' => [], 'i10' => [], 'i20 N' => [], 'i20' => [], 'i30' => [], 'Atos' => [], 'Accent' => [], 'Elantra' => [],
            'Venue' => [], 'Creta' => [], 'Kona' => [], 'Tucson' => [], 'Santa Fe' => [], 'Palisade' => [],
            'Staria' => [], 'H-1' => ['H1'], 'H100' => ['H-100'], 'Ioniq 5' => [], 'Ioniq 6' => [], 'Ioniq' => [],
        ]],
        'Infiniti'      => ['aliases' => [], 'models' => []],
        'Isuzu'         => ['aliases' => [], 'models' => ['D-Max' => ['DMax', 'D Max'], 'MU-X' => ['MUX', 'MU X'], 'KB' => []]],
        'JAC'           => ['aliases' => [], 'models' => ['T6' => [], 'T8' => [], 'T9' => [], 'J2' => [], 'S3' => []]],
        'Jaecoo'        => ['aliases' => [], 'models' => ['J7' => [], 'J8' => []]],
        'Jaguar'        => ['aliases' => [], 'models' => ['XE' => [], 'XF' => [], 'XJ' => [], 'F-Pace' => [], 'E-Pace' => [], 'I-Pace' => [], 'F-Type' => []]],
        'Jeep'          => ['aliases' => [], 'models' => [
            'Grand Cherokee' => [], 'Cherokee' => [], 'Compass' => [], 'Renegade' => [], 'Wrangler' => [], 'Gladiator' => [],
        ]],
        'Jetour'        => ['aliases' => [], 'models' => ['Dashing' => [], 'X70' => [], 'T2' => []]],
        'Kia'           => ['aliases' => [], 'models' => [
            'Picanto' => [], 'Rio' => [], 'Pegas' => [], 'Sonet' => [], 'Seltos' => [], 'Sportage' => [], 'Sorento' => [],
            'Carnival' => [], 'Cerato' => [], 'Soul' => [], 'K2500' => [], 'K2700' => [], 'EV6' => [], 'EV9' => [],
        ]],
        'Lamborghini'   => ['aliases' => [], 'models' => ['Urus' => [], 'Huracan' => ['Huracán'], 'Revuelto' => []]],
        'Land Rover'    => ['aliases' => ['Landrover'], 'models' => [
            'Range Rover Sport' => [], 'Range Rover Velar' => ['Velar'], 'Range Rover Evoque' => ['Evoque'], 'Range Rover' => [],
            'Defender' => [], 'Discovery Sport' => [], 'Discovery' => [], 'Freelander' => [],
        ]],
        'LDV'           => ['aliases' => [], 'models' => ['T60' => [], 'Deliver 9' => []]],
        'Lexus'         => ['aliases' => [], 'models' => ['UX' => [], 'NX' => [], 'RX' => [], 'GX' => [], 'LX' => [], 'IS' => [], 'ES' => [], 'LS' => [], 'LC' => [], 'LBX' => []]],
        'Lincoln'       => ['aliases' => [], 'models' => []],
        'Mahindra'      => ['aliases' => ['Mahindra & Mahindra'], 'models' => [
            'Scorpio-N' => ['Scorpio N'], 'Scorpio Pik-Up' => ['Scorpio Pikup', 'Scorpio Pick-Up', 'Pik Up', 'Pik-Up'], 'Scorpio' => [],
            'XUV300' => ['XUV 300'], 'XUV 3XO' => ['XUV3XO'], 'XUV700' => ['XUV 700'], 'XUV500' => ['XUV 500'],
            'Bolero' => [], 'KUV100' => ['KUV 100'], 'Thar' => [],
        ]],
        'Maserati'      => ['aliases' => [], 'models' => ['Ghibli' => [], 'Levante' => [], 'Grecale' => [], 'Quattroporte' => [], 'MC20' => []]],
        'Mazda'         => ['aliases' => [], 'models' => [
            'Mazda2' => ['2', 'Mazda 2'], 'Mazda3' => ['3', 'Mazda 3'], 'Mazda6' => ['6', 'Mazda 6'],
            'CX-30' => ['CX30'], 'CX-3' => ['CX3'], 'CX-5' => ['CX5'], 'CX-60' => ['CX60'], 'CX-90' => ['CX90'],
            'BT-50' => ['BT50', 'BT 50'], 'MX-5' => ['MX5'],
        ]],
        'McLaren'       => ['aliases' => [], 'models' => []],
        'Mercedes-Benz' => ['aliases' => ['Mercedes', 'Merc', 'MB', 'Benz'], 'models' => [
            'A-Class' => ['A Class'], 'B-Class' => ['B Class'], 'C-Class' => ['C Class'], 'E-Class' => ['E Class'], 'S-Class' => ['S Class'],
            'CLA' => [], 'CLS' => [], 'GLA' => [], 'GLB' => [], 'GLC Coupe' => [], 'GLC' => [], 'GLE Coupe' => [], 'GLE' => [], 'GLS' => [],
            'G-Class' => ['G Class', 'G-Wagon', 'G Wagon'], 'V-Class' => ['V Class'], 'Vito' => [], 'Sprinter' => [], 'X-Class' => ['X Class'],
            'AMG GT' => [], 'EQA' => [], 'EQB' => [], 'EQE' => [], 'EQS' => [], 'SL' => [], 'SLC' => [],
        ]],
        'MG'            => ['aliases' => [], 'models' => ['MG3' => ['3'], 'ZS' => [], 'HS' => [], 'MG4' => [], 'One' => []]],
        'Mini'          => ['aliases' => ['MINI Cooper'], 'models' => [
            'Countryman' => [], 'Clubman' => [], 'Cooper' => ['Hatch'], 'Convertible' => [], 'Paceman' => [],
        ]],
        'Mitsubishi'    => ['aliases' => [], 'models' => [
            'Triton' => [], 'Pajero Sport' => [], 'Pajero' => [], 'ASX' => [], 'Outlander' => [], 'Eclipse Cross' => [],
            'Xpander' => [], 'Mirage' => [],
        ]],
        'NIO'           => ['aliases' => [], 'models' => []],
        'Nissan'        => ['aliases' => [], 'models' => [
            'NP200' => ['NP 200'], 'NP300' => ['NP 300', 'Hardbody'], 'Navara' => [], 'Almera' => [], 'Micra' => [], 'Magnite' => [],
            'Qashqai' => [], 'X-Trail' => ['XTrail', 'X Trail'], 'Juke' => [], 'Patrol' => [], 'Leaf' => [], 'Note' => [], 'Livina' => [],
        ]],
        'OMODA'         => ['aliases' => [], 'models' => ['C5' => [], 'C9' => [], 'E5' => []]],
        'Opel'          => ['aliases' => [], 'models' => [
            'Corsa' => [], 'Astra' => [], 'Mokka' => [], 'Crossland' => ['Crossland X'], 'Grandland' => ['Grandland X'], 'Combo' => [], 'Zafira' => [],
        ]],
        'Peugeot'       => ['aliases' => [], 'models' => [
            '108' => [], '208' => [], '2008' => [], '308' => [], '3008' => [], '5008' => [], 'Landtrek' => [], 'Partner' => [], 'Rifter' => [], 'Expert' => [],
        ]],
        'Polestar'      => ['aliases' => [], 'models' => ['Polestar 2' => ['2'], 'Polestar 3' => ['3'], 'Polestar 4' => ['4']]],
        'Porsche'       => ['aliases' => [], 'models' => ['911' => [], 'Cayenne Coupe' => [], 'Cayenne' => [], 'Macan' => [], 'Panamera' => [], 'Taycan' => [], '718' => ['Boxster', 'Cayman']]],
        'RAM'           => ['aliases' => ['Dodge Ram'], 'models' => ['1500' => [], '2500' => []]],
        'Renault'       => ['aliases' => [], 'models' => [
            'Kwid' => [], 'Triber' => [], 'Kiger' => [], 'Duster' => [], 'Clio' => [], 'Captur' => [], 'Koleos' => [],
            'Sandero' => [], 'Megane' => ['Mégane'], 'Kangoo' => [], 'Trafic' => [],
        ]],
        'Rivian'        => ['aliases' => [], 'models' => []],
        'Rolls-Royce'   => ['aliases' => [], 'models' => ['Cullinan' => [], 'Ghost' => [], 'Phantom' => [], 'Wraith' => [], 'Dawn' => [], 'Spectre' => []]],
        'SEAT'          => ['aliases' => [], 'models' => ['Ibiza' => [], 'Leon' => [], 'Ateca' => [], 'Arona' => []]],
        'Skoda'         => ['aliases' => ['Škoda'], 'models' => ['Fabia' => [], 'Octavia' => [], 'Kamiq' => [], 'Karoq' => [], 'Kodiaq' => [], 'Superb' => [], 'Rapid' => []]],
        'Smart'         => ['aliases' => [], 'models' => ['ForTwo' => [], 'ForFour' => [], '#1' => [], '#3' => []]],
        'Ssangyong'     => ['aliases' => ['KGM'], 'models' => ['Rexton' => [], 'Korando' => [], 'Tivoli' => [], 'Musso' => [], 'Torres' => []]],
        'Subaru'        => ['aliases' => [], 'models' => ['Forester' => [], 'Outback' => [], 'XV' => [], 'Crosstrek' => [], 'Impreza' => [], 'WRX' => [], 'BRZ' => []]],
        'Suzuki'        => ['aliases' => [], 'models' => [
            'Swift Sport' => [], 'Swift Dzire' => [], 'Swift' => [], 'Dzire' => [], 'Baleno' => [], 'Celerio' => [], 'S-Presso' => ['SPresso', 'S Presso'],
            'Ignis' => [], 'Alto' => [], 'Ertiga' => [], 'XL6' => [], 'Vitara Brezza' => [], 'Brezza' => [], 'Grand Vitara' => [], 'Vitara' => [],
            'Fronx' => [], 'Jimny' => [], 'Ciaz' => [], 'Eeco' => [], 'Super Carry' => [],
        ]],
        'Tata'          => ['aliases' => [], 'models' => []],
        'Tesla'         => ['aliases' => [], 'models' => ['Model 3' => [], 'Model Y' => [], 'Model S' => [], 'Model X' => []]],
        'Toyota'        => ['aliases' => [], 'models' => [
            'Hilux' => [], 'Fortuner' => [], 'Land Cruiser Prado' => ['Prado'], 'Land Cruiser 300' => ['LC300'], 'Land Cruiser 79' => ['LC79'],
            'Land Cruiser 70' => ['LC70'], 'Land Cruiser' => ['Landcruiser'], 'Corolla Cross' => [], 'Corolla Quest' => [], 'Corolla' => [],
            'RAV4' => ['RAV 4', 'RAV-4'], 'C-HR' => ['CHR'], 'Starlet' => [], 'Urban Cruiser' => [], 'Vitz' => [], 'Agya' => [],
            'Rumion' => [], 'Avanza' => [], 'Rush' => [], 'Yaris Cross' => [], 'Yaris' => [], 'Etios' => [], 'Prius' => [],
            'Quantum' => [], 'HiAce' => ['Hi Ace', 'Hiace'], 'Hino' => [], 'Camry' => [], 'GR86' => ['86'], 'Supra' => ['GR Supra'],
            'GR Yaris' => [], 'GR Corolla' => [], 'Innova' => [], 'Veloz' => [], 'Raize' => [], 'Belta' => [],
        ]],
        'Volkswagen'    => ['aliases' => ['VW', 'Volkswagon', 'V.W.'], 'models' => [
            'Polo Vivo' => ['Vivo'], 'Polo GTI' => [], 'Polo' => [], 'Golf GTI' => ['GTI'], 'Golf R' => [], 'Golf' => [],
            'T-Cross' => ['TCross', 'T Cross'], 'T-Roc' => ['TRoc', 'T Roc'], 'Tiguan Allspace' => [], 'Tiguan' => [], 'Touareg' => [],
            'Amarok' => [], 'Caddy' => [], 'Transporter' => [], 'Kombi' => [], 'Crafter' => [], 'Jetta' => [], 'Passat' => [],
            'Arteon' => [], 'Up!' => ['Up'], 'Citi Golf' => ['Citi'], 'ID.4' => ['ID4'], 'Taigo' => [],
        ]],
        'Volvo'         => ['aliases' => [], 'models' => ['XC40' => [], 'XC60' => [], 'XC90' => [], 'EX30' => [], 'S60' => [], 'S90' => [], 'V40' => [], 'V60' => [], 'C40' => []]],
        'Xpeng'         => ['aliases' => [], 'models' => []],
        'Zeekr'         => ['aliases' => [], 'models' => []],
    ],

    // Model codes some feeds send instead of the model: the whole text stays in the variant.
    'model_codes' => [
        'BMW'           => [['/^([1-8])\d{2}(i|d|e|is|xi|xd)?\b/i', '$1 Series']],
        'Mercedes-Benz' => [['/^(GLA|GLB|GLC|GLE|GLS|CLA|CLS)\s?\d{2,3}/i', '$1'], ['/^([ABCEGSV])\s?\d{2,3}\b/i', '$1-Class']],
    ],

    'make_moves' => [
        'Range Rover' => ['make' => 'Land Rover', 'model_prefix' => 'Range Rover'],
    ],

    'body_types' => [
        'Sedan'         => ['saloon', 'sedan', '4 door sedan'],
        'Hatchback'     => ['hatch', 'hb', 'hatchback', '5 door hatch', '3 door hatch'],
        'SUV'           => ['suv', 'sport utility', 'sports utility vehicle', '4x4', 'off road', 'offroad'],
        'Bakkie'        => ['bakkie', 'pickup', 'pick up', 'pick-up', 'ute', 'double cab', 'single cab', 'extended cab', 'super cab', 'king cab', 'club cab', 'dc', 'sc'],
        'Coupe'         => ['coupe', 'coupé'],
        'Convertible'   => ['convertible', 'cabriolet', 'cabrio', 'roadster', 'spyder', 'spider'],
        'Station Wagon' => ['station wagon', 'wagon', 'estate', 'touring', 'avant'],
        'MPV'           => ['mpv', 'people carrier', 'minivan', 'multi purpose vehicle'],
        'Minibus'       => ['minibus', 'mini bus', 'taxi', 'bus'],
        'Crossover'     => ['crossover', 'cuv'],
        'Van'           => ['van', 'panel van', 'panelvan', 'delivery van'],
        'Truck'         => ['truck', 'lorry', 'chassis cab'],
    ],
];
