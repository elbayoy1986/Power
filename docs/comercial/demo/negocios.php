<?php
/**
 * Un negocio de ejemplo por cada tipo de restaurante: menú, ingredientes, recetas, combos y promociones.
 * Los precios y costos son ficticios. Los usa sembrar.php para las pantallas y los costos de los PDF.
 */
$ING = "sku,nombre,mostrar_en,minimo,presentacion,trae,unidad,precio,impuesto,tipo\n";
$REC = "plato,ingrediente,cantidad,unidad,se_pierde,rinde,rinde_unidad\n";
$MENU = "sku,nombre,categoria,precio,impuesto,vendible_solo,controla_stock,minimo\n";
$ejemplos = dirname(__DIR__, 2) . '/ejemplos';

return [
    'comida-rapida' => [
        'nombre' => 'Su negocio', 'estrella' => 'HAM-CLA', 'menu' => null,
        'ingredientes' => file_get_contents("$ejemplos/ingredientes.csv"), 'recetas' => file_get_contents("$ejemplos/recetas.csv"),
        'tandas' => ['PRE-SAL' => [2, 160, 'oz']],
    ],

    'restaurante' => [
        'nombre' => 'Su restaurante', 'estrella' => 'CAR-01', 'menu' => file_get_contents("$ejemplos/menu_restaurante.csv"),
        'ingredientes' => $ING . <<<CSV
            ING-CAR,Carne para asar,lb,15,Libra,1,lb,120.00,EXE,
            ING-CHO,Chorizo,u,40,Paquete de 10,10,u,90.00,G15,
            ING-QUE,Queso fresco,lb,8,Libra,1,lb,65.00,EXE,
            ING-CRE,Crema,lb,6,Libra,1,lb,50.00,EXE,
            ING-ARR,Arroz,lb,25,Saco 100 lb,100,lb,1300.00,EXE,
            ING-FRI,Frijoles,lb,20,Saco 100 lb,100,lb,1600.00,EXE,
            ING-MAN,Manteca,lb,5,Libra,1,lb,30.00,G15,
            ING-PLA,Plátano maduro,u,30,Unidad,1,u,5.00,EXE,
            ING-TOR,Tortilla de maíz,u,100,Ciento,100,u,100.00,EXE,
            ING-TOM,Tomate,lb,10,Libra,1,lb,16.00,EXE,
            PRE-FRI,Frijoles fritos,oz,80,,,,,,PREPARACION
            CSV,
        'recetas' => $REC . <<<CSV
            PRE-FRI,ING-FRI,5,lb,0,192,oz
            PRE-FRI,ING-MAN,0.5,lb,0,,
            CAR-01,ING-CAR,6,oz,0,,
            CAR-01,ING-CHO,1,u,0,,
            CAR-01,ING-QUE,1.5,oz,0,,
            CAR-01,ING-CRE,1,oz,0,,
            CAR-01,ING-ARR,3,oz,0,,
            CAR-01,PRE-FRI,4,oz,0,,
            CAR-01,ING-PLA,0.5,u,0,,
            CAR-01,ING-TOR,3,u,0,,
            CAR-01,ING-TOM,1.5,oz,0,,
            CSV,
        'tandas' => ['PRE-FRI' => [1, 192, 'oz']],
    ],

    'pizzeria' => [
        'nombre' => 'Su pizzería', 'estrella' => 'PIZ-PEP', 'menu' => $MENU . <<<CSV
            PIZ-PEP,Pepperoni grande,Pizzas,260.00,G15,1,0,
            PIZ-HAW,Hawaiana grande,Pizzas,265.00,G15,1,0,
            PIZ-MAR,Margarita grande,Pizzas,230.00,G15,1,0,
            PIZ-SUP,Suprema grande,Pizzas,320.00,G15,1,0,
            PIZ-4QU,Cuatro Quesos grande,Pizzas,310.00,G15,1,0,
            PIZ-PEP-P,Pepperoni personal,Pizzas,110.00,G15,1,0,
            MIT-PEP,Pepperoni,Mitades,135.00,G15,0,0,
            MIT-HAW,Hawaiana,Mitades,135.00,G15,0,0,
            MIT-MAR,Margarita,Mitades,125.00,G15,0,0,
            MIT-SUP,Suprema,Mitades,165.00,G15,0,0,
            MIT-4QU,Cuatro Quesos,Mitades,160.00,G15,0,0,
            ENT-PAN,Pan con Ajo,Entradas,75.00,G15,1,0,
            ENT-ALI,Alitas BBQ (8),Entradas,195.00,G15,1,0,
            PAS-LAS,Lasaña,Pastas,165.00,G15,1,0,
            BEB-2LT,Refresco 2 Litros,Bebidas,70.00,G15,1,1,12
            BEB-LAT,Refresco en Lata,Bebidas,30.00,G15,1,1,24
            BEB-TEF,Té Frío,Bebidas,35.00,G15,1,0,
            CER-NAC,Cerveza Nacional,Bebidas,50.00,G18,1,1,24
            CSV,
        'ingredientes' => $ING . <<<CSV
            ING-QUE,Queso mozzarella,lb,15,Bloque 5 lb,5,lb,475.00,EXE,
            ING-PEP,Pepperoni,lb,6,Libra,1,lb,140.00,G15,
            ING-HAR,Harina,lb,50,Saco 50 lb,50,lb,600.00,EXE,
            ING-LEV,Levadura,oz,6,Libra,1,lb,60.00,G15,
            ING-ACE,Aceite,litro,5,Litro,1,litro,55.00,G15,
            ING-TOM,Salsa de tomate,lb,12,Lata 6 lb,6,lb,108.00,G15,
            ING-ESP,Orégano y especias,oz,4,Libra,1,lb,160.00,G15,
            ING-CAJ,Caja para pizza grande,u,50,Paquete de 50,50,u,450.00,G15,
            PRE-MAS,Masa grande,u,20,,,,,,PREPARACION
            PRE-SAL,Salsa para pizza,oz,60,,,,,,PREPARACION
            CSV,
        'recetas' => $REC . <<<CSV
            PRE-MAS,ING-HAR,10,lb,0,16,u
            PRE-MAS,ING-LEV,3,oz,0,,
            PRE-MAS,ING-ACE,200,ml,0,,
            PRE-SAL,ING-TOM,6,lb,0,96,oz
            PRE-SAL,ING-ESP,1,oz,0,,
            PIZ-PEP,ING-PEP,2,oz,0,,
            PIZ-PEP,ING-QUE,7,oz,0,,
            PIZ-PEP,PRE-SAL,4,oz,0,,
            PIZ-PEP,PRE-MAS,1,u,0,,
            PIZ-PEP,ING-CAJ,1,u,0,,
            CSV,
        'tandas' => ['PRE-MAS' => [3, 48, 'u'], 'PRE-SAL' => [2, 192, 'oz']],
        'combos' => [
            ['Pizza Mitad y Mitad', 'Grande, dos sabores en la misma pizza', '270', 'Pizzas', [
                ['Primera mitad', 1, ['MIT-PEP' => '', 'MIT-HAW' => '', 'MIT-MAR' => '', 'MIT-SUP' => '30', 'MIT-4QU' => '25']],
                ['Segunda mitad', 1, ['MIT-PEP' => '', 'MIT-HAW' => '', 'MIT-MAR' => '', 'MIT-SUP' => '30', 'MIT-4QU' => '25']]]],
            ['Noche de Pizza', 'Pizza grande + pan con ajo + refresco 2 L', '360', 'Pizzas', [
                ['Pizza', 1, ['PIZ-PEP' => '', 'PIZ-HAW' => '', 'PIZ-SUP' => '50']], ['Entrada', 1, ['ENT-PAN' => '', 'ENT-ALI' => '110']], ['Bebida', 1, ['BEB-2LT' => '']]]],
        ],
    ],

    'cafeteria' => [
        'nombre' => 'Su cafetería', 'estrella' => 'CAF-CAP', 'menu' => $MENU . <<<CSV
            CAF-CAP,Capuchino,Café,55.00,G15,1,0,
            CAF-AME,Café Americano,Café,35.00,G15,1,0,
            CAF-LAT,Latte,Café,60.00,G15,1,0,
            CAF-MOC,Mocaccino,Café,65.00,G15,1,0,
            CAF-GRA,Granita de Café,Café,75.00,G15,1,0,
            CAF-CHO,Chocolate Caliente,Café,50.00,G15,1,0,
            PAN-CRO,Croissant,Panadería,40.00,G15,1,1,10
            PAN-CRJ,Croissant Jamón y Queso,Panadería,85.00,G15,1,1,6
            PAN-SEM,Semita,Panadería,20.00,G15,1,1,10
            PAN-SAN,Sándwich de Pollo,Panadería,110.00,G15,1,0,
            POS-TRE,Pastel Tres Leches,Postres,80.00,G15,1,1,4
            POS-CHE,Cheesecake,Postres,95.00,G15,1,1,4
            BEB-NAR,Jugo de Naranja,Bebidas,45.00,G15,1,0,
            BEB-AGU,Agua 500 ml,Bebidas,25.00,G15,1,1,24
            CSV,
        'ingredientes' => $ING . <<<CSV
            ING-CAF,Café en grano,lb,8,Libra,1,lb,150.00,EXE,
            ING-LEC,Leche,litro,20,Caja de 12 litros,12,litro,336.00,EXE,
            ING-CAN,Canela en polvo,oz,4,Libra,1,lb,200.00,G15,
            ING-VAS,Vaso con tapa 12 oz,u,100,Paquete de 50,50,u,160.00,G15,
            CSV,
        'recetas' => $REC . <<<CSV
            CAF-CAP,ING-CAN,1,g,0,,
            CAF-CAP,ING-LEC,8,oz fl,0,,
            CAF-CAP,ING-CAF,18,g,0,,
            CAF-CAP,ING-VAS,1,u,0,,
            CSV,
        'combos' => [
            ['Café con Pan', 'El café que prefiera + pan del día', '90', 'Café', [
                ['Café', 1, ['CAF-AME' => '', 'CAF-CAP' => '15', 'CAF-LAT' => '20']], ['Pan', 1, ['PAN-CRO' => '', 'PAN-SEM' => '', 'PAN-CRJ' => '40']]]],
        ],
        'promos' => [['nombre' => '2 capuchinos por L 90, de 2 a 5 p. m.', 'tipo' => 'MIX_PRECIO', 'cantidad_n' => '2', 'precio' => '90', 'hora_inicio' => '14:00', 'hora_fin' => '17:00', 'items' => ['CAF-CAP']]],
    ],

    'bar' => [
        'nombre' => 'Su bar', 'estrella' => 'COC-MIC', 'menu' => $MENU . <<<CSV
            CER-NAC,Cerveza Nacional,Cervezas,50.00,G18,1,1,72
            CER-IMP,Cerveza Importada,Cervezas,75.00,G18,1,1,48
            COC-MIC,Michelada,Cócteles,100.00,G18,1,0,
            COC-MOJ,Mojito,Cócteles,125.00,G18,1,0,
            COC-MAR,Margarita,Cócteles,130.00,G18,1,0,
            LIC-RON,Trago de Ron,Licores,80.00,G18,1,0,
            LIC-TEQ,Shot de Tequila,Licores,90.00,G18,1,0,
            LIC-BOT,Botella de Ron 750 ml,Licores,650.00,G18,1,1,6
            BOQ-MIX,Boquita Mixta,Boquitas,180.00,G15,1,0,
            BOQ-ALI,Alitas Búfalo (8),Boquitas,190.00,G15,1,0,
            BOQ-NAC,Nachos con Carne,Boquitas,150.00,G15,1,0,
            BOQ-TAJ,Tajadas con Queso,Boquitas,90.00,G15,1,0,
            BEB-REF,Refresco en Lata,Bebidas,30.00,G15,1,1,48
            CSV,
        'ingredientes' => $ING . <<<CSV
            ING-JUG,Jugo de tomate y almeja,litro,6,Litro,1,litro,75.00,G15,
            ING-INS,Salsa inglesa y picante,oz fl,12,Botella 10 oz,10,oz fl,60.00,G15,
            ING-LIM,Limón,u,60,Bolsa de 25,25,u,50.00,EXE,
            ING-CHI,Chile con sal,oz,8,Libra,1,lb,180.00,G15,
            PRE-MIC,Mezcla para michelada,oz fl,30,,,,,,PREPARACION
            CSV,
        'recetas' => $REC . <<<CSV
            PRE-MIC,ING-JUG,1,litro,0,36,oz fl
            PRE-MIC,ING-INS,3,oz fl,0,,
            COC-MIC,ING-LIM,1,u,0,,
            COC-MIC,ING-CHI,5,g,0,,
            COC-MIC,PRE-MIC,3,oz fl,0,,
            COC-MIC,CER-NAC,1,u,0,,
            CSV,
        'tandas' => ['PRE-MIC' => [3, 108, 'oz fl']],
        'existencia' => ['CER-NAC' => 190, 'CER-IMP' => 84, 'LIC-BOT' => 7], // para que el conteo se vea como el de un bar
        'costo' => ['CER-NAC' => 22.00, 'CER-IMP' => 38.00, 'LIC-BOT' => 310.00, 'BEB-REF' => 12.00],
        'combos' => [['Cubetazo de 6', '6 cervezas, las que prefieran', '270', 'Cervezas', [['Cervezas', 6, ['CER-NAC' => '', 'CER-IMP' => '25']]]]],
        'promos' => [['nombre' => '2x1 en mojitos, de 5 a 8 p. m.', 'tipo' => 'NXM', 'cantidad_n' => '2', 'cantidad_m' => '1', 'hora_inicio' => '17:00', 'hora_fin' => '20:00', 'items' => ['COC-MOJ']]],
    ],
];
