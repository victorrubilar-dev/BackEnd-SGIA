<?php

namespace Database\Seeders;

use App\Models\Cajon;
use App\Models\Career;
use App\Models\Category;
use App\Models\Location;
use App\Models\Product;
use App\Models\Storeroom;
use App\Models\User;
use App\Services\CodeSequenceService;
use App\Services\EquipmentUnitService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

/**
 * Salas, laboratorios, talleres y pañoles de la Sede Temuco según el listado de la app institucional (dic 2026),
 * y un pañol por área (`docs/panol-por-carrera.md`): Informática (el pañol por defecto, renombrado), Automatización y
 * Diseño (nombre y lugar provisionales). Cada carrera sugiere el pañol de su área; cada área de apoyo tiene pañolero y
 * director. Equipamiento simulado (cantidades inventadas) solo en los laboratorios de las tres áreas y en sus pañoles:
 * las salas de clases y los laboratorios de otras áreas no guardan material de pañol.
 * Repetible: las ubicaciones se buscan por código y el equipamiento se crea solo la primera vez.
 * Uso: php artisan db:seed --class=SedeTemucoSeeder   (después de RealisticDemoSeeder, o solo)
 */
class SedeTemucoSeeder extends Seeder
{
    /**
     * Un pañol por área: código => [nombre, ubicación general, área, pañolero y director (correo, nombre)].
     * El de Informática ya tiene a panol@ y director@ (`DatabaseSeeder`).
     */
    private const STOREROOMS = [
        Storeroom::DEFAULT_CODE => ['Pañol Informática', 'Edificio A, piso 2', Career::AREA_INFORMATICA, null, null],
        'PAN-AUT' => ['Pañol Automatización', 'Edificio A, piso 4', Career::AREA_AUTOMATIZACION,
            ['panol.automatizacion@sgia.cl', 'Luis Painequeo Sandoval'], ['director.automatizacion@sgia.cl', 'Ricardo Toledo Mansilla']],
        'PAN-DIS' => ['Pañol Diseño', 'Edificio A, piso 3 (provisional)', Career::AREA_DISENO,
            ['panol.diseno@sgia.cl', 'Carolina Huenchumilla Soto'], ['director.diseno@sgia.cl', 'Fernanda Ulloa Cárcamo']],
    ];

    /** Salas de clases por edificio y piso. */
    private const CLASSROOMS = [
        'A' => [1 => [101, 102, 103, 104, 105, 106], 2 => [203, 204, 205, 206, 207, 208],
            3 => [301, 302, 303, 304, 305, 306, 307, 308, 309, 310, 311, 312, 313, 314, 315, 316], 4 => [401, 403, 404, 405, 406, 407]],
        'C' => [1 => [101, 102], 2 => [201, 202, 203, 204, 205, 206, 207, 208, 209, 210],
            3 => [301, 302, 303, 304, 305, 306, 307, 308, 309, 310, 311, 312, 313, 314], 4 => [401, 407]],
    ];

    /** Laboratorios, talleres y pañoles: código => [nombre, edificio, piso, tipo, pañol]. Piso 0 = zócalo. */
    private const PLACES = [
        'PINF' => ['Pañol Informática', 'A', 2, Location::TIPO_PANOL, Storeroom::DEFAULT_CODE],
        'PDIS' => ['Pañol Diseño', 'A', 3, Location::TIPO_PANOL, 'PAN-DIS'],
        'PAUT' => ['Pañol Automatización', 'A', 4, Location::TIPO_PANOL, 'PAN-AUT'],
        'A201' => ['Computación', 'A', 2, Location::TIPO_SALA, Storeroom::DEFAULT_CODE],
        'A202' => ['Computación', 'A', 2, Location::TIPO_SALA, Storeroom::DEFAULT_CODE],
        'ALC1' => ['Computación', 'A', 2, Location::TIPO_SALA, Storeroom::DEFAULT_CODE],
        'ALC2' => ['Computación', 'A', 2, Location::TIPO_SALA, Storeroom::DEFAULT_CODE],
        'ALC3' => ['Computación', 'A', 2, Location::TIPO_SALA, Storeroom::DEFAULT_CODE],
        'ALC4' => ['Computación', 'A', 2, Location::TIPO_SALA, Storeroom::DEFAULT_CODE],
        'ALC5' => ['Computación', 'A', 2, Location::TIPO_SALA, Storeroom::DEFAULT_CODE],
        'ALC6' => ['Computación', 'A', 2, Location::TIPO_SALA, Storeroom::DEFAULT_CODE],
        'ALC7' => ['Computación', 'A', 2, Location::TIPO_SALA, Storeroom::DEFAULT_CODE],
        'ALC8' => ['Computación', 'A', 2, Location::TIPO_SALA, Storeroom::DEFAULT_CODE],
        'ALM1' => ['iMac', 'A', 2, Location::TIPO_SALA, 'PAN-DIS'],
        'ALM2' => ['iMac', 'A', 2, Location::TIPO_SALA, 'PAN-DIS'],
        'ALINF' => ['Informática', 'A', 2, Location::TIPO_SALA, Storeroom::DEFAULT_CODE],
        'ALTEL' => ['Telecomunicaciones', 'A', 2, Location::TIPO_SALA, Storeroom::DEFAULT_CODE],
        'ALNET' => ['Networking', 'A', 3, Location::TIPO_SALA, Storeroom::DEFAULT_CODE],
        'ALCS' => ['Aplicaciones Computacionales', 'A', 4, Location::TIPO_SALA, 'PAN-AUT'],
        'ALCR' => ['Automatización, Comunicación y Redes', 'A', 4, Location::TIPO_SALA, 'PAN-AUT'],
        'ALCE' => ['Comandos Eléctricos Industriales', 'A', 4, Location::TIPO_SALA, 'PAN-AUT'],
        'ALCP' => ['Control de Procesos', 'A', 4, Location::TIPO_SALA, 'PAN-AUT'],
        'ALEE' => ['Electricidad y Electrónica', 'A', 4, Location::TIPO_SALA, 'PAN-AUT'],
        'ALEP' => ['Electrónica de Potencia', 'A', 4, Location::TIPO_SALA, 'PAN-AUT'],
        'ALME' => ['Máquinas Eléctricas', 'A', 4, Location::TIPO_SALA, 'PAN-AUT'],
        'ALPLC' => ['PLC', 'A', 4, Location::TIPO_SALA, 'PAN-AUT'],
        'ALPRO' => ['Protecciones MT BT', 'A', 4, Location::TIPO_SALA, 'PAN-AUT'],
        'ATIE' => ['Instalaciones Eléctricas', 'A', 4, Location::TIPO_TALLER, 'PAN-AUT'],
        'DLAU' => ['Automatización, Comunicación y Redes', 'D', null, Location::TIPO_SALA, 'PAN-AUT'],
        'DLPLC1' => ['PLC', 'D', null, Location::TIPO_SALA, 'PAN-AUT'],
        'DLPLC2' => ['PLC', 'D', null, Location::TIPO_SALA, 'PAN-AUT'],
        // Otras áreas: pañol desconocido, quedan en el pañol por defecto.
        'ALFS' => ['Farmacia Simulada', 'A', 1, Location::TIPO_SALA, null],
        'AL01' => ['Simulación Odontológica', 'A', 1, Location::TIPO_SALA, null],
        'AL02' => ['Simulación Odontológica', 'A', 1, Location::TIPO_SALA, null],
        'ALEIC' => ['Leica', 'A', 2, Location::TIPO_SALA, null],
        'ALEIC2' => ['Leica', 'A', 3, Location::TIPO_SALA, null],
        'ATD2' => ['Dibujo', 'A', 2, Location::TIPO_SALA, 'PAN-DIS'],
        'ATD1' => ['Dibujo', 'A', 3, Location::TIPO_SALA, 'PAN-DIS'],
        'ALBM' => ['Biología y Microbiología', 'A', 3, Location::TIPO_SALA, null],
        'ALMI' => ['Microbiología Industrial', 'A', 3, Location::TIPO_SALA, null],
        'ALQ' => ['Química', 'A', 3, Location::TIPO_SALA, null],
        'TC1' => ['Cocina', 'A', 0, Location::TIPO_TALLER, null],
        'BLEE' => ['Electricidad y Electrónica', 'B', 1, Location::TIPO_SALA, 'PAN-AUT'],
        'BLTE' => ['Termofluidos', 'B', 1, Location::TIPO_SALA, null],
        'BTDM' => ['Diagnóstico de Motores', 'B', 1, Location::TIPO_TALLER, null],
        'BTDS1' => ['Dirección, Suspensión y Frenos', 'B', 1, Location::TIPO_TALLER, null],
        'BTDS2' => ['Dirección, Suspensión y Frenos', 'B', 1, Location::TIPO_TALLER, null],
        'BTDI' => ['Diésel', 'B', 1, Location::TIPO_TALLER, null],
        'BTMP1' => ['Maquinaria Pesada', 'B', 1, Location::TIPO_TALLER, null],
        'BTMP2' => ['Maquinaria Pesada', 'B', 1, Location::TIPO_TALLER, null],
        'BTMG1' => ['Mecánica General', 'B', 1, Location::TIPO_TALLER, null],
        'BTMG2' => ['Mecánica General', 'B', 1, Location::TIPO_TALLER, null],
        'BTTR' => ['Transmisiones', 'B', 1, Location::TIPO_TALLER, null],
        'BLCM' => ['Computación Mecánica', 'B', 2, Location::TIPO_SALA, null],
        'BLHI' => ['Hidroneumática', 'B', 2, Location::TIPO_SALA, null],
        'BLMA' => ['Materiales', 'B', 2, Location::TIPO_SALA, null],
        'BLME' => ['Metrología', 'B', 2, Location::TIPO_SALA, null],
        'CTC' => ['Cocina', 'C', 4, Location::TIPO_TALLER, null],
        'CTG1' => ['Gastronomía', 'C', 4, Location::TIPO_TALLER, null],
        'CTG2' => ['Gastronomía', 'C', 4, Location::TIPO_TALLER, null],
        'CTP' => ['Pastelería', 'C', 4, Location::TIPO_TALLER, null],
        'CTRD' => ['Restaurant Didáctico', 'C', 4, Location::TIPO_TALLER, null],
        'DLHS' => ['Hormigones - Mecánica de Suelos', 'D', null, Location::TIPO_SALA, null],
        'DTMH' => ['General de Mantenimiento', 'D', null, Location::TIPO_TALLER, null],
        'TER' => ['Parcela Experimental', null, null, Location::TIPO_TALLER, null],
        'TR1' => ['Terreno', null, null, Location::TIPO_TALLER, null],
        'VIRTUAL' => ['Virtual', null, null, Location::TIPO_SALA, null],
    ];

    /** clave => [nombre, tipo, carrera, categoría, proveedor, precio, prioridad, meses entre mantenciones, calibración, prefijo de serie]. */
    private const PRODUCTS = [
        // Informática, Ciberseguridad y Telecomunicaciones
        'pc_dell' => ['PC Dell OptiPlex 3000 con monitor 24"', 'equipo', 'II', 'Computación', 'compintegral', 689000, 'B', 12, false, 'DOP'],
        'pc_lenovo' => ['PC Lenovo ThinkCentre M70s con monitor 22"', 'equipo', 'AP', 'Computación', 'compintegral', 629000, 'B', 12, false, 'LTC'],
        'pc_hp' => ['PC HP ProDesk 400 G9 con monitor 24"', 'equipo', 'IIA', 'Computación', 'compintegral', 659000, 'B', 12, false, 'HPD'],
        'servidor' => ['Servidor Dell PowerEdge T150', 'equipo', 'IC', 'Computación', 'compintegral', 1890000, 'A', 6, false, 'PET'],
        'firewall' => ['Firewall Fortinet FortiGate 60F', 'equipo', 'IC', 'Ciberseguridad', 'segurinet', 890000, 'A', 6, false, 'FGS'],
        'notebook' => ['Notebook HP ProBook 440 G10', 'equipo', 'II', 'Computación', 'compintegral', 799000, 'A', 6, false, 'HPB'],
        'proyector_portatil' => ['Proyector portátil ViewSonic PA503S', 'equipo', 'II', 'Audiovisual', 'compintegral', 329000, 'B', 12, false, 'VWS'],
        'disco' => ['Disco duro externo Seagate 1 TB (forense)', 'equipo', 'IC', 'Ciberseguridad', 'ciberlab', 59000, 'B', 12, false, 'SGT'],
        'kit_red' => ['Kit de herramientas de red (crimpadora, tester y ponchadora)', 'equipo', 'TSD', 'Redes', 'redsur', 54900, 'C', 12, false, null],
        'router' => ['Router Cisco ISR 4321', 'equipo', 'ISD', 'Redes', 'redsur', 1290000, 'A', 12, false, 'ISR'],
        'switch' => ['Switch Cisco Catalyst 2960-X 24 puertos', 'equipo', 'ISD', 'Redes', 'redsur', 690000, 'A', 12, false, 'C2X'],
        'rack' => ['Rack de piso 42U con patch panel', 'equipo', 'ISD', 'Redes', 'redsur', 459000, 'C', null, false, null],
        'analizador' => ['Analizador de espectro Rigol DSA815', 'equipo', 'ISD', 'Electrónica', 'microtec', 1650000, 'A', 12, true, 'DSA'],
        'fusionadora' => ['Fusionadora de fibra óptica Fujikura 22S', 'equipo', 'ISD', 'Redes', 'redsur', 5900000, 'A', 6, true, 'FJK'],
        'otdr' => ['OTDR EXFO MaxTester 715B', 'equipo', 'TSD', 'Redes', 'redsur', 4200000, 'A', 12, true, 'EXF'],
        'entrenador_tel' => ['Entrenador de telecomunicaciones analógicas y digitales', 'maqueta', 'TSD', 'Electrónica', 'microtec', 980000, 'B', 12, false, null],
        // Automatización, Electrónica y Robótica
        'pc_aut' => ['PC Lenovo ThinkCentre Neo 50s con monitor 24"', 'equipo', 'IAR', 'Computación', 'compintegral', 599000, 'B', 12, false, 'LTN'],
        'entrenador_profinet' => ['Entrenador de redes industriales Profinet', 'maqueta', 'IAR', 'Redes', 'zenner', 1850000, 'B', 12, false, null],
        'switch_ind' => ['Switch industrial Siemens Scalance XB005', 'equipo', 'IAR', 'Redes', 'zenner', 210000, 'B', 12, false, 'SCX'],
        'brazo' => ['Brazo robótico educativo Dobot Magician', 'equipo', 'IAR', 'Robótica', 'zenner', 1690000, 'A', 12, false, 'DBT'],
        'jetson' => ['Kit NVIDIA Jetson Orin Nano para visión artificial', 'equipo', 'IES', 'Electrónica', 'systelec', 589000, 'B', 12, false, 'JTS'],
        'plc' => ['Entrenador PLC Siemens S7-1200', 'equipo', 'IAR', 'Electrónica', 'zenner', 1150000, 'A', 12, false, 'S71'],
        'hmi' => ['Panel HMI Siemens KTP700 Basic', 'equipo', 'IAR', 'Electrónica', 'zenner', 640000, 'B', 12, false, 'KTP'],
        'tablero_comandos' => ['Tablero didáctico de comandos eléctricos', 'maqueta', 'TAR', 'Electricidad', 'electroplus', 750000, 'C', 12, false, null],
        'planta_nivel' => ['Planta didáctica de control de nivel y caudal', 'maqueta', 'TAR', 'Electrónica', 'microtec', 4800000, 'B', 12, false, null],
        'variador' => ['Variador de frecuencia Schneider Altivar 320', 'equipo', 'TAR', 'Electricidad', 'electroplus', 520000, 'B', 12, false, 'ATV'],
        'osciloscopio' => ['Osciloscopio digital Siglent SDS1104X-E', 'equipo', 'ELE', 'Electrónica', 'systelec', 590000, 'A', 6, true, 'SDS'],
        'fuente' => ['Fuente de poder DC triple GW Instek GPS-3303', 'equipo', 'ELE', 'Electrónica', 'systelec', 349000, 'A', 6, true, 'GPS'],
        'generador' => ['Generador de funciones Siglent SDG1032X', 'equipo', 'ELE', 'Electrónica', 'systelec', 399000, 'A', 6, true, 'SDG'],
        'potencia' => ['Módulo entrenador de electrónica de potencia', 'maqueta', 'IES', 'Electrónica', 'systelec', 1350000, 'B', 12, false, null],
        'banco_motores' => ['Banco de pruebas de máquinas eléctricas', 'maqueta', 'IAR', 'Electricidad', 'electroplus', 3900000, 'B', 12, false, null],
        'motor' => ['Motor trifásico didáctico 1 HP', 'equipo', 'TAR', 'Electricidad', 'electroplus', 189000, 'C', 12, false, 'MTR'],
        'rele' => ['Relé de protección didáctico Schneider Sepam S20', 'equipo', 'IAR', 'Electricidad', 'electroplus', 1200000, 'A', 12, true, 'SPM'],
        'subestacion' => ['Maqueta de subestación MT/BT', 'maqueta', 'IAR', 'Electricidad', 'electroplus', 2600000, 'C', 12, false, null],
        'panel_domiciliario' => ['Panel de instalación eléctrica domiciliaria', 'maqueta', 'TAR', 'Electricidad', 'electroplus', 280000, 'C', 12, false, null],
        'megometro' => ['Megóhmetro Fluke 1507', 'equipo', 'TAR', 'Electricidad', 'systelec', 690000, 'A', 12, true, 'F15'],
        'multimetro' => ['Multímetro digital UNI-T UT61E', 'equipo', 'ELE', 'Electricidad', 'systelec', 69000, 'A', 12, true, 'UT6'],
        'pinza' => ['Pinza amperimétrica Fluke 323', 'equipo', 'ELE', 'Electricidad', 'systelec', 149000, 'A', 12, true, 'F32'],
        'kit_aislado' => ['Kit de herramientas aisladas 1000 V', 'equipo', 'TAR', 'Electricidad', 'electroplus', 119000, 'C', 12, false, null],
        // Diseño e Industria Digital
        'imac' => ['iMac 24" M3 8 GB', 'equipo', 'DDW', 'Computación', 'compintegral', 1399000, 'B', 12, false, 'IMC'],
        'workstation' => ['Workstation HP Z2 G9 para modelado 3D', 'equipo', 'ADV', 'Computación', 'compintegral', 1490000, 'A', 12, false, 'HPZ'],
        'mesa_dibujo' => ['Mesa de dibujo técnico regulable', 'equipo', 'DDP', 'Mobiliario', 'graficasur', 159000, 'C', null, false, null],
        'tableta' => ['Tableta digitalizadora Wacom Intuos Pro M', 'equipo', 'DDP', 'Diseño', 'graficasur', 389000, 'B', 12, false, 'WIP'],
        'cintiq' => ['Pantalla interactiva Wacom Cintiq 16', 'equipo', 'ADV', 'Diseño', 'graficasur', 899000, 'A', 12, false, 'WCQ'],
        'camara' => ['Cámara Canon EOS R50 con lente 18-45 mm', 'equipo', 'DDP', 'Audiovisual', 'graficasur', 819000, 'A', 12, false, 'CNR'],
        'tripode' => ['Trípode Manfrotto 190X', 'equipo', 'DDP', 'Audiovisual', 'graficasur', 179000, 'C', null, false, null],
        'luces' => ['Kit de iluminación LED para estudio fotográfico', 'equipo', 'DDP', 'Audiovisual', 'graficasur', 249000, 'C', 12, false, null],
        'vr' => ['Visor de realidad virtual Meta Quest 3', 'equipo', 'VDI', 'Diseño', 'compintegral', 649000, 'A', 12, false, 'MQ3'],
        'impresora3d' => ['Impresora 3D Bambu Lab A1', 'equipo', 'VDI', 'Diseño', 'compintegral', 459000, 'B', 6, false, 'BBL'],
        'plotter' => ['Plotter de corte Silhouette Cameo 5', 'equipo', 'DDW', 'Diseño', 'graficasur', 429000, 'B', 12, false, 'SCM'],
        'coser' => ['Máquina de coser industrial recta Juki DDL-8700', 'equipo', 'DMP', 'Confección', 'graficasur', 589000, 'B', 6, false, 'JKD'],
        'overlock' => ['Máquina overlock industrial Juki MO-6714S', 'equipo', 'PMT', 'Confección', 'graficasur', 699000, 'B', 6, false, 'JKO'],
        'maniqui' => ['Maniquí de confección ajustable', 'equipo', 'DMP', 'Confección', 'graficasur', 129000, 'C', null, false, null],
    ];

    /** Equipamiento por ubicación: código => [[producto, cantidad, cajón]]. Las salas de clases se arman aparte. */
    private const EQUIPMENT = [
        'PDIS' => [['tableta', 15, 'TABLETAS'], ['camara', 6, 'FOTOGRAFIA'], ['tripode', 8, 'FOTOGRAFIA'], ['luces', 4, 'FOTOGRAFIA'],
            ['vr', 8, 'INMERSIVO'], ['impresora3d', 3, 'IMPRESION'], ['plotter', 2, 'IMPRESION'], ['coser', 10, 'CONFECCION'],
            ['overlock', 4, 'CONFECCION'], ['maniqui', 10, 'CONFECCION']],
        'ATD1' => [['mesa_dibujo', 24, 'PUESTOS'], ['cintiq', 12, 'PUESTOS']],
        'ATD2' => [['mesa_dibujo', 20, 'PUESTOS']],
        'PINF' => [['notebook', 20, 'NOTEBOOKS'], ['proyector_portatil', 5, 'AUDIOVISUAL'], ['disco', 6, 'FORENSE'], ['kit_red', 10, 'HERRAMIENTAS']],
        'PAUT' => [['multimetro', 20, 'INSTRUMENTOS'], ['pinza', 10, 'INSTRUMENTOS'], ['kit_aislado', 10, 'HERRAMIENTAS'], ['jetson', 6, 'ELECTRONICA']],
        'A201' => [['pc_hp', 30, 'PUESTOS']],
        'A202' => [['pc_hp', 30, 'PUESTOS']],
        'ALC1' => [['pc_dell', 24, 'PUESTOS']],
        'ALC2' => [['pc_dell', 30, 'PUESTOS']],
        'ALC3' => [['pc_dell', 28, 'PUESTOS']],
        'ALC4' => [['pc_dell', 32, 'PUESTOS']],
        'ALC5' => [['pc_lenovo', 20, 'PUESTOS']],
        'ALC6' => [['pc_lenovo', 26, 'PUESTOS']],
        'ALC7' => [['pc_lenovo', 30, 'PUESTOS']],
        'ALC8' => [['pc_lenovo', 22, 'PUESTOS']],
        'ALM1' => [['imac', 20, 'PUESTOS']],
        'ALM2' => [['workstation', 16, 'PUESTOS']],
        'ALCS' => [['pc_aut', 24, 'PUESTOS']],
        'ALINF' => [['pc_dell', 25, 'PUESTOS'], ['servidor', 2, 'RACK'], ['firewall', 2, 'RACK']],
        'ALNET' => [['pc_lenovo', 16, 'PUESTOS'], ['router', 8, 'RACK-1'], ['switch', 12, 'RACK-2'], ['rack', 2, 'SALA']],
        'ALTEL' => [['pc_hp', 12, 'PUESTOS'], ['analizador', 4, 'BANCOS'], ['fusionadora', 2, 'FIBRA'], ['otdr', 2, 'FIBRA'], ['entrenador_tel', 8, 'BANCOS']],
        'ALCR' => [['pc_aut', 12, 'PUESTOS'], ['entrenador_profinet', 6, 'BANCOS'], ['switch_ind', 6, 'BANCOS'], ['brazo', 4, 'ROBOTICA']],
        'DLAU' => [['entrenador_profinet', 4, 'BANCOS'], ['switch_ind', 4, 'BANCOS']],
        'ALPLC' => [['pc_aut', 10, 'PUESTOS'], ['plc', 10, 'BANCOS'], ['hmi', 6, 'BANCOS']],
        'DLPLC1' => [['plc', 8, 'BANCOS'], ['hmi', 4, 'BANCOS']],
        'DLPLC2' => [['plc', 8, 'BANCOS']],
        'ALCE' => [['tablero_comandos', 10, 'BANCOS']],
        'ALCP' => [['planta_nivel', 3, 'SALA'], ['variador', 6, 'BANCOS']],
        'ALEE' => [['osciloscopio', 10, 'BANCOS'], ['fuente', 10, 'BANCOS'], ['generador', 10, 'BANCOS']],
        'BLEE' => [['osciloscopio', 8, 'BANCOS'], ['fuente', 8, 'BANCOS'], ['generador', 6, 'BANCOS']],
        'ALEP' => [['potencia', 6, 'BANCOS'], ['osciloscopio', 4, 'BANCOS']],
        'ALME' => [['banco_motores', 4, 'SALA'], ['motor', 6, 'BANCOS']],
        'ALPRO' => [['rele', 4, 'BANCOS'], ['subestacion', 2, 'SALA']],
        'ATIE' => [['panel_domiciliario', 12, 'BANCOS'], ['megometro', 4, 'INSTRUMENTOS']],
    ];

    public function run(): void
    {
        if (app()->isProduction()) {
            $this->command?->warn('Datos de demostración deshabilitados en producción.');

            return;
        }

        mt_srand(2026);
        $this->call(DatabaseSeeder::class);
        $admin = User::where('email', 'admin@sgia.cl')->value('id');

        $storerooms = collect(self::STOREROOMS)->map(fn ($s, $code) => Storeroom::updateOrCreate(
            ['code' => $code],
            ['name' => $s[0], 'general_location' => $s[1], 'updated_by' => $admin],
        ));

        // Cada carrera sugiere el pañol de su área; pañolero y director por área (misma contraseña que las cuentas de prueba).
        $password = Hash::make(config('sgia.seed_admin_password') ?? 'Admin1234!');
        foreach (self::STOREROOMS as $code => [, , $area, $panolero, $director]) {
            Career::where('area', $area)->update(['storeroom_id' => $storerooms[$code]->id]);
            $areaCareers = Career::where('area', $area)->pluck('id');
            $head = $director
                ? User::updateOrCreate(['email' => $director[0]], ['name' => $director[1], 'password' => $password, 'role' => User::ROLE_DIRECTOR, 'area' => $area, 'is_active' => true])
                : User::where('email', 'director@sgia.cl')->firstOrFail();
            $head->careers()->sync($areaCareers);
            if ($panolero) {
                User::updateOrCreate(['email' => $panolero[0]], [
                    'name' => $panolero[1], 'password' => $password, 'role' => User::ROLE_WAREHOUSE,
                    'area' => $area, 'is_active' => true, 'storeroom_id' => $storerooms[$code]->id,
                ]);
            }
        }

        $locations = collect($this->places())->map(fn ($p, $code) => Location::firstOrCreate(['code' => $code], [
            'nombre' => "{$code} - {$p[0]}", 'tipo' => $p[3], 'building' => $p[1], 'floor' => $p[2],
            'descripcion' => $this->describe($p), 'storeroom_id' => $p[4] ? $storerooms[$p[4]]->id : null,
            'created_by' => $admin, 'updated_by' => $admin,
        ]));

        // El equipamiento va una sola vez: si ya está el producto base, no se duplican unidades.
        if (! Product::where('name', self::PRODUCTS['notebook'][0])->exists()) {
            $this->equip($locations, $admin);
        }

        $map = app(MapaSalasDemoSeeder::class);
        $locations->each(fn (Location $l) => $map->seedLocation($l->refresh()));

        $this->command?->info(sprintf('Sede Temuco: %d ubicaciones, %d pañoles.', $locations->count(), $storerooms->count()));
    }

    /** Salas de clases y demás ubicaciones, todas con el mismo formato que PLACES. */
    private function places(): array
    {
        $rooms = [];
        foreach (self::CLASSROOMS as $building => $floors) {
            foreach ($floors as $floor => $numbers) {
                foreach ($numbers as $n) {
                    $rooms[$building.$n] = ['Sala de Clases', $building, $floor, Location::TIPO_SALA, null];
                }
            }
        }

        return $rooms + self::PLACES;
    }

    private function describe(array $p): string
    {
        if ($p[1] === null) {
            return "{$p[0]}: sin edificio asignado.";
        }
        $what = match ($p[3]) {
            Location::TIPO_PANOL => $p[0],
            Location::TIPO_TALLER => "Taller de {$p[0]}",
            default => $p[0] === 'Sala de Clases' ? 'Sala de clases' : "Laboratorio de {$p[0]}",
        };
        $where = match (true) {
            $p[2] === null => "Edificio {$p[1]}",
            $p[2] === 0 => "Edificio {$p[1]}, zócalo",
            default => "Edificio {$p[1]}, piso {$p[2]}",
        };

        return "{$what}. {$where}.";
    }

    private function equip($locations, ?int $admin): void
    {
        $codes = app(CodeSequenceService::class);
        $units = app(EquipmentUnitService::class);
        $careers = Career::pluck('id', 'code');
        $suppliers = DemoSupplierSeeder::suppliers();
        $products = [];
        $lastSerial = [];

        $place = function (string $key, Location $location, int $count, string $drawer) use (&$products, &$lastSerial, $codes, $units, $careers, $suppliers, $admin) {
            $cajon = Cajon::firstOrCreate(['location_id' => $location->id, 'codigo' => $drawer], [
                'descripcion' => "{$drawer} en {$location->nombre}", 'created_by' => $admin, 'updated_by' => $admin,
            ]);
            [$name, $type, $career, $category, $supplier, $price, $priority, $months, $calibration, $serial] = self::PRODUCTS[$key];

            // La ubicación del producto es la primera donde aparece; cada unidad queda en el cajón de su sala.
            $products[$key] ??= Product::create([
                'barcode' => $codes->forType($type, $careers[$career]),
                'name' => $name, 'description' => $name, 'type' => $type, 'quantity' => 0, 'stock_minimo' => 0,
                'supplier_id' => $suppliers[$supplier]->id, 'cajon_id' => $cajon->id, 'location_id' => $location->id,
                'area' => $category, 'category_id' => Category::firstOrCreate(['name' => $category])->id, 'career_id' => $careers[$career],
                'reference_price' => $price, 'maintenance_priority' => $priority, 'requires_calibration' => $calibration,
                'maintenance_frequency_months' => $months, 'is_active' => true, 'created_by' => $admin, 'updated_by' => $admin,
            ]);

            // Series correlativas desde un inicio al azar: al azar puro se repiten (la serie es única en todo el sistema).
            $serials = [];
            if ($serial) {
                $first = $lastSerial[$serial] ??= mt_rand(100000, 800000);
                $serials = array_map(fn ($i) => sprintf('%s-%06d', $serial, $first + $i), range(1, $count));
                $lastSerial[$serial] += $count;
            }
            $units->createUnits($products[$key], $count, ['cajon_id' => $cajon->id], $admin, $serials);
        };

        foreach ($locations as $code => $location) {
            foreach (self::EQUIPMENT[$code] ?? [] as [$key, $count, $drawer]) {
                $place($key, $location, $count, $drawer);
            }
        }
    }
}
