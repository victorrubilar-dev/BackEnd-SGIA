<?php

namespace Database\Seeders;

use App\Enums\SupplierArea;
use App\Models\AnnualBudget;
use App\Models\Cajon;
use App\Models\Career;
use App\Models\Category;
use App\Models\ChartTemplate;
use App\Models\EquipmentUnit;
use App\Models\Estante;
use App\Models\FailedLogin;
use App\Models\IncidentReport;
use App\Models\InvoiceIntake;
use App\Models\Loan;
use App\Models\LoanItem;
use App\Models\Location;
use App\Models\LoginRecord;
use App\Models\MaintenanceDocument;
use App\Models\MaintenanceRecord;
use App\Models\OracleCategory;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\PurchaseRequest;
use App\Models\Quotation;
use App\Models\QuotationSupplier;
use App\Models\Storeroom;
use App\Models\Student;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Zona;
use App\Rules\ChileanRut;
use App\Services\AnnualBudgetService;
use App\Services\BarcodeService;
use App\Services\CodeSequenceService;
use App\Services\EquipmentUnitService;
use App\Services\InvoiceIntakeService;
use App\Services\LoanService;
use App\Services\MaintenanceRecordService;
use App\Services\PurchaseService;
use App\Services\RoomMapService;
use App\Services\StockAlertService;
use App\Services\UserChartService;
use Dompdf\Dompdf;
use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Único seeder de demostración (reemplaza a DemoCasesSeeder, SedeTemucoSeeder, DefensaDemoSeeder, DemoSupplierSeeder,
 * MapaSalasDemoSeeder, InvoiceDemoSeeder y DemoMetricsSeeder). Arma la Sede Temuco completa para la defensa:
 * - las 129 salas, laboratorios, talleres y pañoles reales (códigos de la app institucional), con plano y cajones;
 * - un pañol por área (Informática, Automatización y Diseño) con su pañolero y director, y las 16 carreras;
 * - inventario con marca, modelo, serie, código de activo por unidad y fechas de mantención; maquetas armadas por
 *   INACAP con sus equipos montados e insumos usados; insumos por pañol con stock holgado, crítico y agotado;
 * - presupuestos 2025 (cerrado) y 2026 por área, consumidos por compras facturadas a lo largo del año;
 * - un caso por cada valor de campo en préstamos, devoluciones, novedades, mantenciones y compras;
 * - el flujo de compras de la defensa (`SGIA/defensa/GUION.md`): 4 insumos bajo el stock mínimo.
 * Detalle en `docs/datos-demo.md`. Deja sin procesar la factura 1 (Electroplus, pilas).
 * Uso: php artisan migrate:fresh --seed   (con APP_ENV=local lo llama DatabaseSeeder; destruye la BD local)
 * Con la BD ya sembrada, `php artisan db:seed --class=DemoSeeder` solo vuelve a dejar el caso de la defensa.
 */
class DemoSeeder extends Seeder
{
    /** Proveedores: clave => [razón social, RUT, dirección, correo, teléfono, rubro, contacto, áreas] (≥3 activos por área). */
    public const SUPPLIERS = [
        'electroplus' => ['Soc. Electroplus Ltda.', '77.929.326-2', 'General Mackenna #494, Temuco', 'electro2024temuco@gmail.com', '+56 9 6109 6655', 'Artículos eléctricos', 'Electroplus', ['telecomunicaciones']],
        'arbol' => ['Árbolvisual SpA', '77.883.292-5', 'Nueva York 53 of 61, Santiago', 'mgonzalez@arbolvisual.cl', '+56 2 2638 4410', 'Material publicitario y arte oficina', 'M. González', ['diseno']],
        'systelec' => ['Systelec Electrónica Limitada', '78.481.580-3', 'Conchalí, Santiago', 'systelec070@gmail.com', '+56 2 2736 2200', 'Equipamiento e insumos electrónicos', 'Ventas Systelec', ['telecomunicaciones', 'informatica']],
        'zenner' => ['Sociedad de Inversiones en Tecnología ZE', '76.088.347-6', 'Porvenir 474, Santiago', 'carlos.iglesias@zenner.cl', '+56 2 2840 1500', 'Automatización', 'Carlos Iglesias', ['informatica']],
        'microtec' => ['Microtec SpA', '96.532.730-4', 'Salar Ascotán, Parque Enea 1281, Santiago', 'eduardopalma@micro.cl', '+56 2 2595 4600', 'Instrumentación industrial', 'Cristián Flores', ['telecomunicaciones']],
        'redsur' => ['Redes del Sur SpA', '76.412.905-1', 'Manuel Montt 1120, Temuco', 'ventas@redesdelsur.cl', '+56 45 2218 770', 'Redes y telecomunicaciones', 'Marcela Aravena', ['telecomunicaciones', 'ciberseguridad']],
        'compintegral' => ['Computación Integral Ltda.', '79.554.210-6', 'Bulnes 540, Temuco', 'cotizaciones@compintegral.cl', '+56 45 2234 900', 'Computación y notebooks', 'Rodrigo Henríquez', ['informatica', 'diseno']],
        'ciberlab' => ['CiberLab Chile SpA', '77.120.668-K', 'Av. Providencia 1760, Santiago', 'contacto@ciberlab.cl', '+56 2 2951 3300', 'Ciberseguridad y forense', 'Natalia Pizarro', ['ciberseguridad', 'informatica']],
        'graficasur' => ['Gráfica del Sur SpA', '76.543.219-7', 'Antonio Varas 876, Temuco', 'ventas@graficadelsur.cl', '+56 45 2276 410', 'Impresión, plotters e insumos de diseño', 'Paula Catrileo', ['diseno']],
        'segurinet' => ['SeguriNet Ltda.', '77.345.120-6', 'Av. Alemania 0671, Temuco', 'cotizaciones@segurinet.cl', '+56 45 2290 115', 'Seguridad informática y licencias', 'Felipe Ñanco', ['ciberseguridad', 'informatica']],
    ];

    /** Defensa: nombre => [stock actual, stock mínimo, cantidad a pedir, precio de referencia]. Calzan con `SGIA/defensa/*.pdf`. */
    public const DEFENSA = [
        'Sensor ultrasónico de distancia' => [2, 10, 30, 2490],
        'Módulo relé de un canal' => [1, 8, 25, 1890],
        'Cables jumper macho macho' => [0, 6, 20, 1990],
        'Pinza pelacables automática' => [1, 4, 10, 12990],
    ];

    /** Un pañol por área: código => [nombre, ubicación general, área, pañolero, director]. Informática ya tiene panol@ y director@. */
    private const STOREROOMS = [
        Storeroom::DEFAULT_CODE => ['Pañol Informática', 'Edificio A, piso 2', Career::AREA_INFORMATICA, null, null],
        'PAN-AUT' => ['Pañol Automatización', 'Edificio A, piso 4', Career::AREA_AUTOMATIZACION,
            ['panol.automatizacion@sgia.cl', 'Luis Painequeo Sandoval'], ['director.automatizacion@sgia.cl', 'Ricardo Toledo Mansilla']],
        'PAN-DIS' => ['Pañol Diseño', 'Edificio A, piso 3', Career::AREA_DISENO,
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
        // Otras áreas de la sede: sin pañol propio en el sistema.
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

    /**
     * Equipos y maquetas: clave => [nombre, tipo, carrera, categoría, proveedor, precio, prioridad, meses entre mantenciones,
     * calibración, prefijo de serie, marca, modelo, descripción]. Las maquetas las arma INACAP: sin proveedor, marca ni modelo.
     */
    private const PRODUCTS = [
        // Informática, Ciberseguridad y Telecomunicaciones
        'pc_dell' => ['Computador de escritorio con monitor 24"', 'equipo', 'II', 'Computación', 'compintegral', 689000, 'B', 12, false, 'DOP', 'Dell', 'OptiPlex 3000 Tower', 'Intel Core i5-12500, 16 GB RAM, SSD 512 GB, monitor Dell P2422H, teclado y mouse.'],
        'pc_lenovo' => ['Computador de escritorio con monitor 22"', 'equipo', 'AP', 'Computación', 'compintegral', 629000, 'B', 12, false, 'LTC', 'Lenovo', 'ThinkCentre M70s Gen 3', 'Intel Core i5-12400, 16 GB RAM, SSD 256 GB, monitor ThinkVision E22-28.'],
        'pc_hp' => ['Computador de escritorio con monitor 24" (IA)', 'equipo', 'IIA', 'Computación', 'compintegral', 659000, 'B', 12, false, 'HPD', 'HP', 'ProDesk 400 G9', 'Intel Core i7-12700, 32 GB RAM, SSD 1 TB, para modelos de IA y ciencia de datos.'],
        'servidor' => ['Servidor de torre', 'equipo', 'IC', 'Computación', 'compintegral', 1890000, 'A', 6, false, 'PET', 'Dell', 'PowerEdge T150', 'Xeon E-2314, 32 GB ECC, 2 discos de 2 TB en RAID 1, para virtualización.'],
        'firewall' => ['Firewall de próxima generación', 'equipo', 'IC', 'Ciberseguridad', 'segurinet', 890000, 'A', 6, false, 'FGS', 'Fortinet', 'FortiGate 60F', 'Firewall UTM con licencia educativa; para prácticas de segmentación y hardening.'],
        'notebook' => ['Notebook', 'equipo', 'II', 'Computación', 'compintegral', 799000, 'A', 6, false, 'HPB', 'HP', 'ProBook 440 G10', 'Intel Core i5-1335U, 16 GB RAM, SSD 512 GB, se presta con cargador.'],
        'proyector_portatil' => ['Proyector portátil', 'equipo', 'II', 'Audiovisual', 'compintegral', 329000, 'B', 12, false, 'VWS', 'ViewSonic', 'PA503S', '3.800 lúmenes, SVGA, con cable HDMI y control remoto.'],
        'disco' => ['Disco duro externo 1 TB (forense)', 'equipo', 'IC', 'Ciberseguridad', 'ciberlab', 59000, 'B', 12, false, 'SGT', 'Seagate', 'One Touch 1 TB', 'Disco para adquisición de imágenes forenses; se borra con DoD 5220 al devolverlo.'],
        'kit_red' => ['Kit de herramientas de red', 'equipo', 'TSD', 'Redes', 'redsur', 54900, 'C', null, false, null, 'Klein Tools', 'VDV001-819', 'Crimpadora RJ45, tester de continuidad y ponchadora 110.'],
        'router' => ['Router de servicios integrados', 'equipo', 'ISD', 'Redes', 'redsur', 1290000, 'A', 12, false, 'ISR', 'Cisco', 'ISR 4321', 'Router con 2 puertos GE y módulo NIM; para CCNA y enrutamiento dinámico.'],
        'switch' => ['Switch administrable 24 puertos', 'equipo', 'ISD', 'Redes', 'redsur', 690000, 'A', 12, false, 'C2X', 'Cisco', 'Catalyst 2960-X 24', '24 puertos GE + 4 SFP; VLAN, STP y port security.'],
        'ap' => ['Access point Wi-Fi 6', 'equipo', 'ISD', 'Redes', 'redsur', 129000, 'B', 12, false, 'UAP', 'Ubiquiti', 'UniFi U6 Lite', 'Wi-Fi 6 doble banda con PoE; administrado por controladora UniFi.'],
        'rack' => ['Rack de piso 42U con patch panel', 'equipo', 'ISD', 'Redes', 'redsur', 459000, 'C', null, false, null, 'Linkbasic', 'NCB42-610', 'Rack 600x1000 con 2 patch panel Cat6 y bandeja de ventilación.'],
        'analizador' => ['Analizador de espectro', 'equipo', 'ISD', 'Electrónica', 'microtec', 1650000, 'A', 12, true, 'DSA', 'Rigol', 'DSA815', '9 kHz a 1,5 GHz con generador de tracking.'],
        'fusionadora' => ['Fusionadora de fibra óptica', 'equipo', 'ISD', 'Redes', 'redsur', 5900000, 'A', 6, true, 'FJK', 'Fujikura', '22S', 'Fusión por alineamiento de núcleo; incluye cortadora y horno.'],
        'otdr' => ['OTDR', 'equipo', 'TSD', 'Redes', 'redsur', 4200000, 'A', 12, true, 'EXF', 'EXFO', 'MaxTester 715B', 'Reflectómetro 1310/1550 nm para certificación de enlaces.'],
        'certificador' => ['Certificador de cableado', 'equipo', 'ISD', 'Redes', 'redsur', 260000, 'B', 12, true, 'FMS', 'Fluke Networks', 'MicroScanner2', 'Mapa de cableado, longitud y PoE.'],
        'raspberry' => ['Computador de placa reducida', 'equipo', 'IC', 'Electrónica', 'ciberlab', 95000, 'B', 12, false, 'RPI', 'Raspberry Pi', '4 Model B 4 GB', 'Con fuente oficial, carcasa y microSD con Kali Linux.'],
        'pineapple' => ['Auditor de redes inalámbricas', 'equipo', 'IC', 'Ciberseguridad', 'ciberlab', 210000, 'A', 12, false, 'WPM', 'Hak5', 'WiFi Pineapple Mark VII', 'Solo para prácticas autorizadas en la red de laboratorio.'],
        'camara_ip' => ['Cámara IP domo 4 MP', 'equipo', 'IC', 'Ciberseguridad', 'ciberlab', 59000, 'C', 12, false, 'HKV', 'Hikvision', 'DS-2CD2143G2-I', 'Cámara PoE con visión nocturna; para prácticas de seguridad física y IoT.'],
        'tablet' => ['Tablet', 'equipo', 'II', 'Computación', 'compintegral', 169990, 'B', 12, false, 'SGT', 'Samsung', 'Galaxy Tab A9', 'Tablet para evaluaciones en sala; se entrega con funda y cargador.'],
        'nas' => ['Almacenamiento en red (NAS)', 'equipo', 'II', 'Computación', 'compintegral', 459000, 'A', 6, false, 'SYN', 'Synology', 'DS224+', '2 bahías con discos de 4 TB en RAID 1.'],
        'ups' => ['UPS 1500 VA', 'equipo', 'II', 'Electricidad', 'electroplus', 219000, 'B', 12, false, 'APC', 'APC', 'Back-UPS BX1500M', 'Respaldo para el rack de laboratorio.'],
        'proyector_viejo' => ['Proyector (retirado)', 'equipo', 'II', 'Audiovisual', 'compintegral', 210000, 'C', null, false, 'EPO', 'Epson', 'PowerLite S12', 'Modelo descontinuado; ambas unidades se dieron de baja.'],
        'maq_lan' => ['Maqueta de red LAN empresarial', 'maqueta', 'ISD', 'Redes', null, 1850000, 'B', 12, false, null, null, null, 'Red de oficina con router, switch y access point montados en tablero; se usa en Redes de Computadores.'],
        'maq_fibra' => ['Maqueta de red de fibra óptica FTTH', 'maqueta', 'ISD', 'Redes', null, 950000, 'B', 12, false, null, null, null, 'Distribución FTTH con caja terminal, splitter y patch cords.'],
        'maq_soc' => ['Maqueta de centro de operaciones de seguridad (SOC)', 'maqueta', 'IC', 'Ciberseguridad', null, 620000, 'B', 12, false, null, null, null, 'Sensores con Raspberry Pi y cámara IP para monitoreo de eventos.'],
        'entrenador_tel' => ['Entrenador de telecomunicaciones analógicas y digitales', 'maqueta', 'TSD', 'Electrónica', null, 980000, 'C', 12, false, null, null, null, 'Módulos de modulación AM/FM, PCM y ASK armados en el taller.'],
        // Automatización, Electrónica y Robótica
        'pc_aut' => ['Computador de escritorio con monitor 24" (automatización)', 'equipo', 'IAR', 'Computación', 'compintegral', 599000, 'B', 12, false, 'LTN', 'Lenovo', 'ThinkCentre Neo 50s', 'Con TIA Portal y Factory IO instalados.'],
        'switch_ind' => ['Switch industrial no administrable', 'equipo', 'IAR', 'Redes', 'zenner', 210000, 'B', 12, false, 'SCX', 'Siemens', 'Scalance XB005', '5 puertos, montaje en riel DIN.'],
        'brazo' => ['Brazo robótico educativo', 'equipo', 'IAR', 'Robótica', 'zenner', 1690000, 'A', 12, false, 'DBT', 'Dobot', 'Magician', '4 ejes con efectores de ventosa, pinza y láser.'],
        'jetson' => ['Kit de visión artificial', 'equipo', 'IES', 'Electrónica', 'systelec', 589000, 'B', 12, false, 'JTS', 'NVIDIA', 'Jetson Orin Nano', 'Kit de desarrollo con cámara CSI.'],
        'plc' => ['Entrenador PLC', 'equipo', 'IAR', 'Electrónica', 'zenner', 1150000, 'A', 12, false, 'S71', 'Siemens', 'S7-1200 CPU 1214C', 'Maletín con entradas y salidas cableadas a bornes.'],
        'hmi' => ['Panel HMI 7"', 'equipo', 'IAR', 'Electrónica', 'zenner', 640000, 'B', 12, false, 'KTP', 'Siemens', 'KTP700 Basic', 'Pantalla táctil Profinet.'],
        'variador' => ['Variador de frecuencia 1,5 kW', 'equipo', 'TAR', 'Electricidad', 'electroplus', 520000, 'B', 12, false, 'ATV', 'Schneider Electric', 'Altivar 320', 'Entrada monofásica, salida trifásica.'],
        'osciloscopio' => ['Osciloscopio digital 4 canales', 'equipo', 'ELE', 'Electrónica', 'systelec', 590000, 'A', 6, true, 'SDS', 'Siglent', 'SDS1104X-E', '100 MHz, 1 GSa/s, con 4 sondas.'],
        'fuente' => ['Fuente de poder DC triple', 'equipo', 'ELE', 'Electrónica', 'systelec', 349000, 'A', 6, true, 'GPS', 'GW Instek', 'GPS-3303', '2 x 0-30 V 3 A + 5 V fijo.'],
        'generador' => ['Generador de funciones', 'equipo', 'ELE', 'Electrónica', 'systelec', 399000, 'A', 6, true, 'SDG', 'Siglent', 'SDG1032X', '2 canales, 30 MHz.'],
        'motor' => ['Motor trifásico didáctico 1 HP', 'equipo', 'TAR', 'Electricidad', 'electroplus', 189000, 'C', 12, false, 'MTR', 'WEG', 'W22 1 HP', 'Con base y acople para banco de pruebas.'],
        'rele' => ['Relé de protección', 'equipo', 'IAR', 'Electricidad', 'electroplus', 1200000, 'A', 12, true, 'SPM', 'Schneider Electric', 'Sepam S20', 'Protección de sobrecorriente para la maqueta de subestación.'],
        'megometro' => ['Megóhmetro', 'equipo', 'TAR', 'Electricidad', 'systelec', 690000, 'A', 12, true, 'F15', 'Fluke', '1507', 'Medición de aislamiento hasta 1.000 V.'],
        'multimetro' => ['Multímetro digital', 'equipo', 'ELE', 'Electricidad', 'systelec', 69000, 'A', 12, true, 'UT6', 'UNI-T', 'UT61E+', 'True RMS, con puntas y estuche.'],
        'pinza' => ['Pinza amperimétrica', 'equipo', 'ELE', 'Electricidad', 'systelec', 149000, 'A', 12, true, 'F32', 'Fluke', '323', 'True RMS 400 A AC.'],
        'kit_aislado' => ['Kit de herramientas aisladas 1000 V', 'equipo', 'TAR', 'Electricidad', 'electroplus', 119000, 'C', null, false, null, 'Wera', 'Kraftform VDE', 'Destornilladores, alicates y pelacables certificados.'],
        'cautin' => ['Estación de soldadura', 'equipo', 'ELE', 'Electrónica', 'systelec', 145000, 'B', 12, false, 'HKO', 'Hakko', 'FX-888D', 'Con punta cónica de repuesto.'],
        'esp32' => ['Kit de desarrollo IoT', 'equipo', 'IES', 'Electrónica', 'systelec', 12900, 'C', null, false, null, 'Espressif', 'ESP32 DevKitC', 'Placa ESP32, protoboard y sensores.'],
        'tarjeta' => ['Tarjeta de interconexión Modbus TCP a Profibus DP', 'equipo', 'IAR', 'Electrónica', 'zenner', 3787000, 'A', 12, false, 'TMB', 'GCA', 'EN-024806', 'Pasarela de comunicación para el taller de automatización.'],
        'valvula' => ['Válvula on/off con switch de posición', 'equipo', 'IAR', 'Electrónica', 'microtec', 2390500, 'A', 12, false, 'VLV', 'Bray', 'Serie 30', 'Válvula de bola de 1 cuerpo, acero carbono, para la planta de nivel.'],
        'entrenador_profinet' => ['Entrenador de redes industriales Profinet', 'maqueta', 'IAR', 'Redes', null, 1850000, 'B', 12, false, null, null, null, 'Tablero con switch industrial, PLC y bornes Profinet.'],
        'tablero_comandos' => ['Tablero didáctico de comandos eléctricos', 'maqueta', 'TAR', 'Electricidad', null, 750000, 'C', 12, false, null, null, null, 'Contactores, relés térmicos y botoneras sobre riel DIN.'],
        'planta_nivel' => ['Planta didáctica de control de nivel y caudal', 'maqueta', 'TAR', 'Electrónica', null, 4800000, 'B', 12, false, null, null, null, 'Estanques, bomba con variador y control con PLC.'],
        'potencia' => ['Módulo entrenador de electrónica de potencia', 'maqueta', 'IES', 'Electrónica', null, 1350000, 'B', 12, false, null, null, null, 'Rectificadores, choppers e inversor monofásico.'],
        'banco_motores' => ['Banco de pruebas de máquinas eléctricas', 'maqueta', 'IAR', 'Electricidad', null, 3900000, 'B', 12, false, null, null, null, 'Motor trifásico acoplado a freno con variador.'],
        'subestacion' => ['Maqueta de subestación MT/BT', 'maqueta', 'IAR', 'Electricidad', null, 2600000, 'C', 12, false, null, null, null, 'Celdas de media tensión a escala con relé de protección.'],
        'panel_domiciliario' => ['Panel de instalación eléctrica domiciliaria', 'maqueta', 'TAR', 'Electricidad', null, 280000, 'C', 12, false, null, null, null, 'Tablero con automáticos, diferencial y circuitos de enchufe e iluminación.'],
        'maq_iot' => ['Maqueta de domótica IoT', 'maqueta', 'IES', 'Electrónica', null, 360000, 'C', 12, false, null, null, null, 'Casa a escala con sensores y actuadores controlados por ESP32.'],
        // Diseño e Industria Digital
        'imac' => ['Computador todo en uno', 'equipo', 'DDW', 'Computación', 'compintegral', 1399000, 'B', 12, false, 'IMC', 'Apple', 'iMac 24" M3 8 GB', 'Con Adobe Creative Cloud educativo.'],
        'workstation' => ['Estación de trabajo para modelado 3D', 'equipo', 'ADV', 'Computación', 'compintegral', 1490000, 'A', 12, false, 'HPZ', 'HP', 'Z2 G9', 'Intel Core i7, 32 GB RAM, NVIDIA RTX A2000.'],
        'mesa_dibujo' => ['Mesa de dibujo técnico regulable', 'equipo', 'DDP', 'Mobiliario', 'graficasur', 159000, 'C', null, false, null, 'Ofimueble', 'Tecnica 90', 'Cubierta 90x60 con inclinación regulable.'],
        'tableta' => ['Tableta digitalizadora', 'equipo', 'DDP', 'Diseño', 'graficasur', 389000, 'B', 12, false, 'WIP', 'Wacom', 'Intuos Pro M', 'Con lápiz Pro Pen 2.'],
        'cintiq' => ['Pantalla interactiva', 'equipo', 'ADV', 'Diseño', 'graficasur', 899000, 'A', 12, false, 'WCQ', 'Wacom', 'Cintiq 16', 'Pantalla 15,6" Full HD con lápiz.'],
        'camara' => ['Cámara fotográfica mirrorless', 'equipo', 'DDP', 'Audiovisual', 'graficasur', 819000, 'A', 12, false, 'CNR', 'Canon', 'EOS R50', 'Con lente 18-45 mm, batería extra y bolso.'],
        'tripode' => ['Trípode', 'equipo', 'DDP', 'Audiovisual', 'graficasur', 179000, 'C', null, false, null, 'Manfrotto', '190X', 'Con rótula de bola.'],
        'luces' => ['Kit de iluminación LED para estudio', 'equipo', 'DDP', 'Audiovisual', 'graficasur', 249000, 'C', 12, false, null, 'Godox', 'SL60W', '2 focos con softbox y pedestal.'],
        'vr' => ['Visor de realidad virtual', 'equipo', 'VDI', 'Diseño', 'compintegral', 649000, 'A', 12, false, 'MQ3', 'Meta', 'Quest 3 128 GB', 'Con correa Elite y estuche.'],
        'impresora3d' => ['Impresora 3D', 'equipo', 'VDI', 'Diseño', 'compintegral', 459000, 'B', 6, false, 'BBL', 'Bambu Lab', 'A1', 'Volumen 256 mm³, con AMS lite.'],
        'plotter' => ['Plotter de corte', 'equipo', 'DDW', 'Diseño', 'graficasur', 429000, 'B', 12, false, 'SCM', 'Silhouette', 'Cameo 5', 'Corte de vinilo y papel hasta 30 cm.'],
        'coser' => ['Máquina de coser industrial recta', 'equipo', 'DMP', 'Confección', 'graficasur', 589000, 'B', 6, false, 'JKD', 'Juki', 'DDL-8700', 'Con motor servo silencioso.'],
        'overlock' => ['Máquina overlock industrial', 'equipo', 'PMT', 'Confección', 'graficasur', 699000, 'B', 6, false, 'JKO', 'Juki', 'MO-6714S', '4 hilos.'],
        'maniqui' => ['Maniquí de confección ajustable', 'equipo', 'DMP', 'Confección', 'graficasur', 129000, 'C', null, false, null, 'Dritz', 'My Double', 'Talla ajustable S a L.'],
        'maq_vitrina' => ['Maqueta de vitrina de moda con iluminación', 'maqueta', 'DMP', 'Confección', null, 540000, 'C', 12, false, null, null, null, 'Vitrina a escala para práctica de visual merchandising.'],
    ];

    /** Insumos: clave => [nombre, carrera, categoría, proveedor, stock, mínimo, precio, pañol, cajón, marca, modelo]. */
    private const SUPPLIES = [
        // Pañol Informática
        'utp' => ['Cable UTP Cat6 (metro)', 'ISD', 'Redes', 'redsur', 420, 100, 650, 'PINF', 'INS-REDES', 'Furukawa', 'Gigalan Cat6'],
        'rj45' => ['Conector RJ45 Cat6', 'ISD', 'Redes', 'redsur', 260, 80, 250, 'PINF', 'INS-REDES', 'Panduit', 'SP688-C'],
        'consola' => ['Cable de consola RJ45 a USB', 'ISD', 'Redes', 'redsur', 5, 5, 7800, 'PINF', 'INS-REDES', 'Cisco', 'CAB-CONSOLE-USB'],
        'patch_fibra' => ['Patch cord de fibra LC-LC 2 m', 'ISD', 'Redes', 'redsur', 40, 15, 4900, 'PINF', 'INS-REDES', 'Furukawa', 'LC-LC OM3'],
        'canaleta' => ['Canaleta PVC 20x10 mm (tira 2 m)', 'ISD', 'Electricidad', 'electroplus', 3, 10, 1500, 'PINF', 'INS-REDES', 'Legrand', 'DLP 20x10'],
        'bridas' => ['Bridas plásticas 200 mm (bolsa 100)', 'ISD', 'Electricidad', 'electroplus', 18, 5, 2300, 'PINF', 'INS-REDES', 'HellermannTyton', 'T50R'],
        'hdmi' => ['Cable HDMI 2 m', 'II', 'Audiovisual', 'compintegral', 12, 4, 3990, 'PINF', 'INS-COMPUTO', 'Ugreen', 'HD104'],
        'pasta' => ['Pasta térmica (jeringa 4 g)', 'II', 'Computación', 'compintegral', 7, 6, 3500, 'PINF', 'INS-COMPUTO', 'Arctic', 'MX-4'],
        'alcohol' => ['Alcohol isopropílico 99% (1 L)', 'II', 'Computación', 'compintegral', 4, 3, 6900, 'PINF', 'INS-COMPUTO', null, null],
        'pendrive' => ['Pendrive 32 GB (arranque forense)', 'IC', 'Ciberseguridad', 'ciberlab', 16, 6, 5900, 'PINF', 'INS-COMPUTO', 'Kingston', 'DataTraveler Exodia 32 GB'],
        'microsd' => ['Tarjeta microSD 32 GB', 'IC', 'Ciberseguridad', 'ciberlab', 0, 5, 6500, 'PINF', 'INS-COMPUTO', 'SanDisk', 'Ultra 32 GB'],
        'cinta_doble' => ['Cinta doble faz 24 mm', null, 'Computación', 'compintegral', 15, 5, 2990, 'PINF', 'INS-COMPUTO', '3M', 'Scotch 24 mm'],
        'hub' => ['Hub USB 2.0 de 4 puertos (descontinuado)', 'II', 'Computación', 'compintegral', 3, 0, null, 'PINF', 'INS-COMPUTO', null, null],
        'carton' => ['Cartón corrugado 1,2x5', 'II', 'Audiovisual', 'arbol', 0, 2, 12370, 'PINF', 'INS-COMPUTO', null, null],
        'aaa' => ['Pila Duracell AAA alcalina 2400', 'AP', 'Electricidad', 'electroplus', 0, 10, 1190, 'PINF', 'INS-ELECTRONICA', 'Duracell', 'AAA LR03'],
        'aa' => ['Pila Duracell AA alcalina tira x 12', 'AP', 'Electricidad', 'electroplus', 0, 10, 1200, 'PINF', 'INS-ELECTRONICA', 'Duracell', 'AA LR6'],
        'guantes' => ['Guantes de seguridad Ansell Nitrilo Hyflex 11-800', 'ISD', 'Seguridad', 'systelec', 0, 20, 4632, 'PINF', 'EPP', 'Ansell', 'HyFlex 11-800'],
        'gafas' => ['Gafas de seguridad Raptor Tech claras', 'ISD', 'Seguridad', 'systelec', 0, 10, 620, 'PINF', 'EPP', 'Steelpro', 'Raptor Tech'],
        'cinta' => ['Cinta seguridad peligro amarilla-negra 100 m x 48 mm', 'ISD', 'Seguridad', 'systelec', 0, 2, 3468, 'PINF', 'EPP', null, null],
        // Pañol Automatización
        'estano' => ['Estaño 60/40 (rollo 100 g)', 'ELE', 'Electrónica', 'systelec', 14, 5, 9500, 'PAUT', 'INS-ELECTRONICA', 'Kester', '24-6040-0027'],
        'resistencias' => ['Resistencias 1/4 W surtidas (pack 100)', 'ELE', 'Electrónica', 'systelec', 55, 20, 1800, 'PAUT', 'INS-ELECTRONICA', null, null],
        'protoboard' => ['Protoboard 830 puntos', 'ELE', 'Electrónica', 'systelec', 24, 10, 4200, 'PAUT', 'INS-ELECTRONICA', null, 'MB-102'],
        'termo' => ['Tubo termocontraíble surtido (kit)', 'ELE', 'Electrónica', 'systelec', 9, 4, 5200, 'PAUT', 'INS-ELECTRONICA', '3M', 'FP-301'],
        'cr2032' => ['Pila botón CR2032 (blíster 5)', 'ELE', 'Electricidad', 'electroplus', 2, 6, 2500, 'PAUT', 'INS-ELECTRONICA', 'Panasonic', 'CR2032'],
        'fusibles' => ['Fusibles 5 A (caja 100)', 'TAR', 'Electricidad', 'electroplus', 22, 8, 2900, 'PAUT', 'INS-ELECTRICO', 'Bussmann', 'S505-5-R'],
        'aislante' => ['Cinta aislante negra 18 mm', 'TAR', 'Electricidad', 'electroplus', 34, 10, 1200, 'PAUT', 'INS-ELECTRICO', '3M', 'Temflex 1700'],
        'contactores' => ['Contactor tripolar 9 A bobina 220 V', 'TAR', 'Electricidad', 'electroplus', 70, 10, 18900, 'PAUT', 'INS-ELECTRICO', 'Schneider Electric', 'LC1D09M7'],
        'borneras' => ['Bornera riel DIN 4 mm²', 'TAR', 'Electricidad', 'electroplus', 400, 100, 690, 'PAUT', 'INS-ELECTRICO', 'Phoenix Contact', 'UT 4'],
        'cable_electrico' => ['Cable eléctrico THHN 1,5 mm² (metro)', 'TAR', 'Electricidad', 'electroplus', 600, 150, 390, 'PAUT', 'INS-ELECTRICO', 'Madeco', 'THHN 16 AWG'],
        'cable_profinet' => ['Cable industrial Profinet (metro)', 'IAR', 'Redes', 'zenner', 120, 40, 2900, 'PAUT', 'INS-ELECTRICO', 'Siemens', '6XV1840-2AH10'],
        // Pañol Diseño
        'filamento' => ['Filamento PLA 1,75 mm (rollo 1 kg)', 'VDI', 'Diseño', 'compintegral', 5, 3, 15990, 'PDIS', 'INS-DISENO', 'Bambu Lab', 'PLA Basic'],
        'vinilo' => ['Vinilo de corte (rollo 30 cm x 3 m)', 'DDW', 'Diseño', 'graficasur', 20, 6, 8900, 'PDIS', 'INS-DISENO', 'Oracal', '651'],
        'papel_plotter' => ['Papel bond para plotter (rollo 91 cm x 45 m)', 'DDP', 'Diseño', 'graficasur', 6, 2, 18900, 'PDIS', 'INS-DISENO', null, null],
        'sd_camara' => ['Tarjeta SD 64 GB para cámara', 'DDP', 'Audiovisual', 'graficasur', 10, 4, 12990, 'PDIS', 'INS-DISENO', 'SanDisk', 'Extreme 64 GB'],
        'tela' => ['Tela popelina (metro)', 'DMP', 'Confección', 'graficasur', 80, 20, 2990, 'PDIS', 'INS-CONFECCION', null, null],
        'hilo' => ['Hilo de coser poliéster (cono 5.000 m)', 'PMT', 'Confección', 'graficasur', 25, 8, 3490, 'PDIS', 'INS-CONFECCION', 'Coats', 'Epic'],
        'agujas' => ['Agujas para máquina industrial (pack 10)', 'DMP', 'Confección', 'graficasur', 12, 5, 4590, 'PDIS', 'INS-CONFECCION', 'Organ', 'DBx1'],
    ];

    /** Unidades por ubicación: código => [[producto, cantidad, cajón]]. Las salas de clases no guardan material de pañol. */
    private const EQUIPMENT = [
        'PINF' => [['notebook', 12, 'NOTEBOOKS'], ['tablet', 8, 'NOTEBOOKS'], ['nas', 2, 'NOTEBOOKS'], ['proyector_portatil', 5, 'AUDIOVISUAL'],
            ['ups', 4, 'AUDIOVISUAL'], ['proyector_viejo', 2, 'AUDIOVISUAL'], ['disco', 6, 'FORENSE'], ['raspberry', 10, 'ELECTRONICA'],
            ['pineapple', 4, 'SEGURIDAD'], ['camara_ip', 6, 'SEGURIDAD'], ['kit_red', 10, 'HERRAMIENTAS'], ['certificador', 4, 'HERRAMIENTAS'], ['ap', 8, 'REDES']],
        'PAUT' => [['multimetro', 20, 'INSTRUMENTOS'], ['pinza', 10, 'INSTRUMENTOS'], ['megometro', 2, 'INSTRUMENTOS'], ['kit_aislado', 10, 'HERRAMIENTAS'],
            ['jetson', 6, 'ELECTRONICA'], ['cautin', 8, 'ELECTRONICA'], ['esp32', 20, 'ELECTRONICA']],
        'PDIS' => [['tableta', 15, 'TABLETAS'], ['camara', 6, 'FOTOGRAFIA'], ['tripode', 8, 'FOTOGRAFIA'], ['luces', 4, 'FOTOGRAFIA'],
            ['vr', 8, 'INMERSIVO'], ['impresora3d', 3, 'IMPRESION'], ['plotter', 2, 'IMPRESION'], ['coser', 10, 'CONFECCION'],
            ['overlock', 4, 'CONFECCION'], ['maniqui', 10, 'CONFECCION'], ['maq_vitrina', 1, 'CONFECCION']],
        'ATD1' => [['mesa_dibujo', 24, 'PUESTOS'], ['cintiq', 12, 'PUESTOS']],
        'ATD2' => [['mesa_dibujo', 20, 'PUESTOS']],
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
        'ALINF' => [['pc_dell', 25, 'PUESTOS'], ['servidor', 2, 'RACK'], ['firewall', 2, 'RACK'], ['maq_soc', 2, 'MAQUETAS']],
        'ALNET' => [['pc_lenovo', 16, 'PUESTOS'], ['router', 8, 'RACK-1'], ['switch', 12, 'RACK-2'], ['rack', 2, 'SALA'], ['maq_lan', 3, 'MAQUETAS']],
        'ALTEL' => [['pc_hp', 12, 'PUESTOS'], ['analizador', 4, 'BANCOS'], ['fusionadora', 2, 'FIBRA'], ['otdr', 2, 'FIBRA'],
            ['entrenador_tel', 8, 'BANCOS'], ['maq_fibra', 2, 'MAQUETAS']],
        'ALCR' => [['pc_aut', 12, 'PUESTOS'], ['entrenador_profinet', 6, 'BANCOS'], ['switch_ind', 6, 'BANCOS'], ['brazo', 4, 'ROBOTICA']],
        'DLAU' => [['entrenador_profinet', 4, 'BANCOS'], ['switch_ind', 4, 'BANCOS']],
        'ALPLC' => [['pc_aut', 10, 'PUESTOS'], ['plc', 10, 'BANCOS'], ['hmi', 6, 'BANCOS']],
        'DLPLC1' => [['plc', 8, 'BANCOS'], ['hmi', 4, 'BANCOS']],
        'DLPLC2' => [['plc', 8, 'BANCOS']],
        'ALCE' => [['tablero_comandos', 10, 'BANCOS']],
        'ALCP' => [['planta_nivel', 3, 'SALA'], ['variador', 6, 'BANCOS']],
        'ALEE' => [['osciloscopio', 10, 'BANCOS'], ['fuente', 10, 'BANCOS'], ['generador', 10, 'BANCOS'], ['maq_iot', 3, 'MAQUETAS']],
        'BLEE' => [['osciloscopio', 8, 'BANCOS'], ['fuente', 8, 'BANCOS'], ['generador', 6, 'BANCOS']],
        'ALEP' => [['potencia', 6, 'BANCOS'], ['osciloscopio', 4, 'BANCOS']],
        'ALME' => [['banco_motores', 4, 'SALA'], ['motor', 6, 'BANCOS']],
        'ALPRO' => [['rele', 4, 'BANCOS'], ['subestacion', 2, 'SALA']],
        'ATIE' => [['panel_domiciliario', 12, 'BANCOS'], ['megometro', 4, 'INSTRUMENTOS']],
    ];

    /** Piezas de cada maqueta (por unidad): clave => [[equipo => unidades], [insumo => cantidad]]. Sin piezas: entrenador_tel y potencia. */
    private const SCALE_MODEL_PARTS = [
        'maq_lan' => [['router' => 1, 'switch' => 1, 'ap' => 1], ['utp' => 10, 'rj45' => 12]],
        'maq_fibra' => [['switch' => 1], ['patch_fibra' => 4]],
        'maq_soc' => [['raspberry' => 2, 'camara_ip' => 1], ['pendrive' => 1]],
        'entrenador_profinet' => [['switch_ind' => 1, 'plc' => 1], ['cable_profinet' => 3]],
        'tablero_comandos' => [[], ['contactores' => 3, 'borneras' => 10, 'cable_electrico' => 15]],
        'planta_nivel' => [['variador' => 1, 'plc' => 1], []],
        'banco_motores' => [['motor' => 1, 'variador' => 1], []],
        'subestacion' => [['rele' => 1], ['fusibles' => 2]],
        'panel_domiciliario' => [[], ['cable_electrico' => 10, 'aislante' => 1]],
        'maq_iot' => [['esp32' => 2], ['protoboard' => 1, 'resistencias' => 1]],
        'maq_vitrina' => [['luces' => 1, 'maniqui' => 1], ['tela' => 3]],
    ];

    /** Asignaturas por carrera (préstamos). */
    private const SUBJECTS = [
        'AP' => ['Programación Orientada a Objetos', 'Desarrollo Web', 'Base de Datos'],
        'IC' => ['Ciberseguridad Aplicada', 'Hacking Ético', 'Análisis Forense'],
        'IIA' => ['Aprendizaje Automático', 'Ciencia de Datos', 'Visión por Computador'],
        'II' => ['Infraestructura de TI', 'Administración de Sistemas', 'Gestión de Proyectos TI'],
        'ISD' => ['Redes de Computadores', 'Telecomunicaciones I', 'Cableado Estructurado'],
        'TSD' => ['Fibra Óptica', 'Redes Inalámbricas', 'Telefonía IP'],
        'ELE' => ['Electrónica Digital', 'Circuitos Eléctricos', 'Instrumentación'],
        'IAR' => ['Automatización Industrial', 'Robótica', 'Redes Industriales'],
        'IES' => ['Electrónica de Potencia', 'Sistemas Embebidos', 'Control Automático'],
        'TAR' => ['Comandos Eléctricos', 'Controladores Lógicos Programables', 'Instalaciones Eléctricas'],
        'ADV' => ['Animación 3D', 'Modelado de Personajes', 'Motores de Videojuegos'],
        'DMP' => ['Patronaje', 'Confección', 'Taller de Colección'],
        'DDP' => ['Fotografía Digital', 'Ilustración Digital', 'Diseño Editorial'],
        'DDW' => ['Diseño Web', 'Diseño de Interfaces', 'Producción Gráfica'],
        'PMT' => ['Producción de Moda', 'Confección Industrial', 'Textiles'],
        'VDI' => ['Realidad Virtual', 'Diseño de Niveles', 'Prototipado 3D'],
    ];

    /** Plano de cada ubicación: medidas por tipo (cm), zonas en proporción [x, y, ancho, largo] y cajones por estante. */
    private const DIMENSIONS = [
        Location::TIPO_SALA => [1000, 600],
        Location::TIPO_PANOL => [1200, 800],
        Location::TIPO_TALLER => [1400, 900],
        Location::TIPO_BODEGA => [1600, 1000],
    ];

    private const ZONAS = [
        'Zona A' => [0.05, 0.08, 0.42, 0.84],
        'Zona B' => [0.52, 0.08, 0.43, 0.36],
        'Zona C' => [0.52, 0.52, 0.43, 0.40],
    ];

    private const CAJONES_POR_ESTANTE = 2;

    private int $admin;

    /** @var array<string, Product> */
    private array $products = [];

    /** @var array<string, int> */
    private array $lastSerial = [];

    /** @var array<string, int> */
    private array $assetYear = [];

    private int $assetSeq = 0;

    public function __construct(
        private readonly RoomMapService $map,
        private readonly EquipmentUnitService $units,
        private readonly CodeSequenceService $codes,
    ) {}

    public function run(): void
    {
        if (app()->isProduction()) {
            $this->command?->warn('Datos de demostración deshabilitados en producción.');

            return;
        }

        mt_srand(2026);
        // Corrido solo: primero la base (en local DatabaseSeeder llama a este seeder si no hay productos).
        if (! User::where('email', 'admin@sgia.cl')->exists()) {
            $this->call(DatabaseSeeder::class);
        }
        // Ya sembrada: solo vuelve a dejar el caso de la defensa (repetible antes de la presentación).
        if (Product::exists()) {
            $this->defensa();

            return;
        }

        $admin = User::where('email', 'admin@sgia.cl')->firstOrFail();
        $this->admin = $admin->id;
        $director = User::where('email', config('sgia.seed_director_email'))->firstOrFail();
        $panolero = User::where('email', 'panol@sgia.cl')->firstOrFail();
        $password = Hash::make(config('sgia.seed_admin_password') ?? 'Admin1234!');
        $careers = Career::pluck('id', 'code');

        $suppliers = self::suppliers();
        $storerooms = $this->storerooms($password);
        $locations = $this->places($storerooms);
        $this->supplyCatalog($locations, $careers, $suppliers);
        $this->equipment($locations, $careers, $suppliers);
        $this->scaleModelParts();
        $locations->each(fn (Location $l) => $this->seedLocation($l->refresh()));
        $products = collect($this->products);

        $budgets = $this->budgets($careers);
        $teachers = $this->teachers($password);
        $students = $this->students($careers);
        $panol2 = $this->staff($password, $careers);

        $this->purchasing($admin, $director, $suppliers, $products, $budgets);
        $this->loans($teachers, $students, $careers, $panol2);
        $this->loanCases($panolero, $teachers, $students, $products, $locations, $careers);
        $this->maintenance($panolero, $suppliers);
        $this->maintenanceCases($panolero, $teachers, $suppliers, $products, $locations);
        $this->incidents($teachers, $products);
        $this->inventoryCases($products);
        $this->invoiceCases($director, $products, $budgets, $careers);
        $this->access($teachers);
        $this->dashboards();
        // Al final: no altera el azar de lo anterior y el cajón SIN-CAJON queda sin estante.
        $this->looseUnits($locations);
        $this->defensa();

        $this->command?->info(sprintf(
            'Demo Sede Temuco: %d ubicaciones, %d pañoles, %d productos, %d unidades (%d en maquetas), %d préstamos, %d OC, %d solicitudes de compra, %d facturas, %d mantenciones, %d informes, %d estudiantes, %d usuarios. Factura 1 (Electroplus) pendiente.',
            Location::count(), Storeroom::count(), Product::count(), EquipmentUnit::count(), EquipmentUnit::whereNotNull('parent_unit_id')->count(),
            Loan::count(), Purchase::count(), PurchaseRequest::count(), InvoiceIntake::count(), MaintenanceRecord::count(),
            IncidentReport::count(), Student::count(), User::count()
        ));
    }

    /**
     * Crea o actualiza los proveedores de demostración con sus áreas (idempotente por RUT).
     *
     * @return Collection<string, Supplier>
     */
    public static function suppliers(): Collection
    {
        return collect(self::SUPPLIERS)->map(function (array $d) {
            $supplier = Supplier::updateOrCreate(['rut' => ChileanRut::normalize($d[1])], [
                'name' => $d[0], 'address' => $d[2], 'email' => $d[3], 'phone' => $d[4],
                'category' => $d[5], 'contact_name' => $d[6], 'is_active' => true,
            ]);
            $supplier->syncAreas($d[7]);

            return $supplier;
        });
    }

    /** @return array<string, int> proveedores de demostración por área */
    public static function activeCountByArea(): array
    {
        return collect(SupplierArea::values())
            ->mapWithKeys(fn (string $area) => [$area => collect(self::SUPPLIERS)->filter(fn ($d) => in_array($area, $d[7], true))->count()])
            ->all();
    }

    /**
     * Un pañol por área; cada carrera sugiere el de su área; pañolero y director por área.
     *
     * @return Collection<string, Storeroom>
     */
    private function storerooms(string $password): Collection
    {
        $storerooms = collect(self::STOREROOMS)->map(fn ($s, $code) => Storeroom::updateOrCreate(
            ['code' => $code],
            ['name' => $s[0], 'general_location' => $s[1], 'updated_by' => $this->admin],
        ));

        foreach (self::STOREROOMS as $code => [, , $area, $panolero, $director]) {
            Career::where('area', $area)->update(['storeroom_id' => $storerooms[$code]->id]);
            $head = $director
                ? User::updateOrCreate(['email' => $director[0]], ['name' => $director[1], 'password' => $password, 'role' => User::ROLE_DIRECTOR, 'area' => $area, 'is_active' => true])
                : User::where('email', config('sgia.seed_director_email'))->firstOrFail();
            $head->careers()->sync(Career::where('area', $area)->pluck('id'));
            if ($panolero) {
                User::updateOrCreate(['email' => $panolero[0]], [
                    'name' => $panolero[1], 'password' => $password, 'role' => User::ROLE_WAREHOUSE,
                    'area' => $area, 'is_active' => true, 'storeroom_id' => $storerooms[$code]->id,
                ]);
            }
        }
        User::where('email', config('sgia.seed_director_email'))->update(['name' => config('sgia.seed_director_name'), 'run' => config('sgia.seed_director_run') ? ChileanRut::normalize(config('sgia.seed_director_run')) : null, 'area' => Career::AREA_INFORMATICA]);
        User::where('email', 'panol@sgia.cl')->update(['name' => 'Patricio Huenchullán Vera', 'storeroom_id' => $storerooms[Storeroom::DEFAULT_CODE]->id]);

        return $storerooms;
    }

    /**
     * Las 129 ubicaciones reales: salas de clases (sin pañol) y laboratorios, talleres y pañoles con el pañol de su área.
     *
     * @param  Collection<string, Storeroom>  $storerooms
     * @return Collection<string, Location>
     */
    private function places(Collection $storerooms): Collection
    {
        $rooms = [];
        foreach (self::CLASSROOMS as $building => $floors) {
            foreach ($floors as $floor => $numbers) {
                foreach ($numbers as $n) {
                    $rooms[$building.$n] = ['Sala de Clases', $building, $floor, Location::TIPO_SALA, null];
                }
            }
        }

        return collect($rooms + self::PLACES)->map(fn ($p, $code) => Location::firstOrCreate(['code' => $code], [
            'nombre' => "{$code} - {$p[0]}", 'tipo' => $p[3], 'building' => $p[1], 'floor' => $p[2],
            'descripcion' => $this->describe($p), 'storeroom_id' => $p[4] ? $storerooms[$p[4]]->id : null,
            'created_by' => $this->admin, 'updated_by' => $this->admin,
        ]));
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

    private function cajon(Location $location, string $codigo): Cajon
    {
        return Cajon::firstOrCreate(['location_id' => $location->id, 'codigo' => $codigo], [
            'descripcion' => "{$codigo} en {$location->nombre}", 'created_by' => $this->admin, 'updated_by' => $this->admin,
        ]);
    }

    /** Insumos de cada pañol, con marca y modelo cuando corresponde; uno inactivo y uno sin carrera. */
    private function supplyCatalog(Collection $locations, Collection $careers, Collection $suppliers): void
    {
        foreach (self::SUPPLIES as $key => [$name, $career, $category, $supplier, $qty, $min, $price, $place, $drawer, $brand, $model]) {
            $location = $locations[$place];
            $this->products[$key] = Product::create([
                'barcode' => $career ? $this->codes->forType(Product::TYPE_SUPPLY, $careers[$career]) : app(BarcodeService::class)->generateUniqueCode(),
                'name' => $name, 'description' => $name, 'brand' => $brand, 'model' => $model, 'type' => Product::TYPE_SUPPLY,
                'quantity' => $qty, 'stock_minimo' => $min, 'supplier_id' => $suppliers[$supplier]->id,
                'cajon_id' => $this->cajon($location, $drawer)->id, 'location_id' => $location->id,
                'area' => $category, 'category_id' => Category::firstOrCreate(['name' => $category])->id,
                'career_id' => $career ? $careers[$career] : null, 'reference_price' => $price, 'maintenance_priority' => 'C',
                'is_active' => $key !== 'hub', 'created_by' => $this->admin, 'updated_by' => $this->admin,
            ]);
        }
    }

    /** Equipos y maquetas en sus laboratorios y pañoles; también los dos equipos que aún no llegan (OC de prueba4 y prueba5). */
    private function equipment(Collection $locations, Collection $careers, Collection $suppliers): void
    {
        foreach (self::EQUIPMENT as $code => $rows) {
            foreach ($rows as [$key, $count, $drawer]) {
                $cajon = $this->cajon($locations[$code], $drawer);
                $this->product($key, $locations[$code], $cajon, $careers, $suppliers);
                $this->addUnits($key, $count, $cajon);
            }
        }
        foreach (['tarjeta', 'valvula'] as $key) {
            $this->product($key, $locations['PAUT'], $this->cajon($locations['PAUT'], 'ELECTRONICA'), $careers, $suppliers);
        }
    }

    /** Producto de un equipo o maqueta: su ubicación es la primera donde aparece. */
    private function product(string $key, Location $location, Cajon $cajon, Collection $careers, Collection $suppliers): Product
    {
        [$name, $type, $career, $category, $supplier, $price, $priority, $months, $calibration, , $brand, $model, $description] = self::PRODUCTS[$key];

        return $this->products[$key] ??= Product::create([
            'barcode' => $this->codes->forType($type, $careers[$career]),
            'name' => $name, 'description' => $description, 'brand' => $brand, 'model' => $model, 'type' => $type,
            'quantity' => 0, 'stock_minimo' => 0,
            'supplier_id' => $supplier ? $suppliers[$supplier]->id : null, 'cajon_id' => $cajon->id, 'location_id' => $location->id,
            'area' => $category, 'category_id' => Category::firstOrCreate(['name' => $category])->id, 'career_id' => $careers[$career],
            'reference_price' => $price, 'maintenance_priority' => $priority, 'requires_calibration' => $calibration,
            'maintenance_frequency_months' => $months, 'is_active' => $key !== 'proyector_viejo',
            'created_by' => $this->admin, 'updated_by' => $this->admin,
        ]);
    }

    /**
     * Unidades con serie correlativa, código de activo (equipos y maquetas desde $100.000) y última y próxima mantención.
     *
     * @return Collection<int, EquipmentUnit>
     */
    private function addUnits(string $key, int $count, Cajon $cajon): Collection
    {
        [, , , , , $price, , $months, , $prefix] = self::PRODUCTS[$key];
        $serials = [];
        if ($prefix) {
            // Correlativas desde un inicio al azar (la serie es única en todo el sistema).
            $first = $this->lastSerial[$prefix] ??= mt_rand(100000, 800000);
            $serials = array_map(fn ($i) => sprintf('%s-%06d', $prefix, $first + $i), range(1, $count));
            $this->lastSerial[$prefix] += $count;
        }
        $created = $this->units->createUnits($this->products[$key], $count, ['cajon_id' => $cajon->id], $this->admin, $serials);
        $year = $this->assetYear[$key] ??= mt_rand(2021, 2025);

        foreach ($created as $unit) {
            if ($months) {
                $last = now()->subDays(mt_rand(10, (int) ($months * 33)));
                $unit->forceFill(['last_maintenance_at' => $last, 'next_maintenance_at' => $last->copy()->addMonths($months)])->saveQuietly();
            }
            if ($price >= 100000) {
                // El NAS comparte un código de activo: quedan con sufijo -01 y -02.
                $this->units->assignAssetCode($unit, $key === 'nas' ? 'AF-2024-00077' : sprintf('AF-%d-%05d', $year, ++$this->assetSeq));
            }
        }

        return $created;
    }

    /** Cada maqueta lleva sus propios equipos montados (`en_maqueta`) e insumos usados (descontados del stock). */
    private function scaleModelParts(): void
    {
        foreach (self::SCALE_MODEL_PARTS as $key => [$equipos, $insumos]) {
            foreach (EquipmentUnit::with('cajon')->where('product_id', $this->products[$key]->id)->orderBy('id')->get() as $unit) {
                $ids = [];
                foreach ($equipos as $part => $n) {
                    $ids = [...$ids, ...$this->addUnits($part, $n, $unit->cajon)->pluck('id')->all()];
                }
                if ($ids !== []) {
                    $this->units->attachComponents($unit, $ids, $this->admin);
                }
                foreach ($insumos as $supply => $quantity) {
                    $this->units->attachSupply($unit, $this->products[$supply]->id, $quantity, $this->admin);
                }
            }
        }

        // Historial: a una maqueta de red se le cambiaron patch cords (los viejos se gastaron) y se devolvió un sobrante.
        $lan = EquipmentUnit::where('product_id', $this->products['maq_lan']->id)->orderBy('id')->firstOrFail();
        $spent = $this->units->attachSupply($lan, $this->products['patch_fibra']->id, 2, $this->admin);
        $this->units->detachSupply($lan, $spent, 'gastado', $this->admin);
        $returned = $this->units->attachSupply($lan, $this->products['bridas']->id, 1, $this->admin);
        $this->units->detachSupply($lan, $returned, 'devuelto', $this->admin);
    }

    /**
     * Presupuesto 2026 por área (abierto) y 2025 (cerrado, casi consumido). El modelo lo liga a la carrera que representa
     * a su área: devuelve, por código de carrera, el presupuesto 2026 de su área.
     */
    private function budgets(Collection $careers): Collection
    {
        $areas = [
            Career::AREA_INFORMATICA => ['II', 48_000_000, 44_000_000, 1_250_000],
            Career::AREA_AUTOMATIZACION => ['IAR', 42_000_000, 39_000_000, 820_000],
            Career::AREA_DISENO => ['DDW', 26_000_000, 24_000_000, 2_150_000],
        ];
        $byArea = [];
        foreach ($areas as $area => [$code, $amount2026, $amount2025, $left2025]) {
            AnnualBudget::create([
                'career_id' => $careers[$code], 'year' => 2025, 'initial_amount' => $amount2025, 'available_amount' => $left2025,
                'reserved_amount' => 0, 'created_by' => $this->admin, 'updated_by' => $this->admin,
            ]);
            $byArea[$area] = AnnualBudget::create([
                'career_id' => $careers[$code], 'year' => 2026, 'initial_amount' => $amount2026, 'available_amount' => $amount2026,
                'reserved_amount' => 0, 'created_by' => $this->admin, 'updated_by' => $this->admin,
            ]);
        }

        return Career::pluck('area', 'code')->map(fn ($area) => $byArea[$area]);
    }

    /** Docentes de las tres áreas (uno inactivo). La cuenta de presentación docente@ es de Informática. */
    private function teachers(string $password): Collection
    {
        $names = Career::pluck('name', 'code');
        $teachers = collect([
            ['Carlos Muñoz Henríquez', 'ISD'], ['Patricia Soto Alarcón', 'II'], ['Andrés Rojas Quezada', 'IC'],
            ['Daniela Fuentes Maturana', 'AP'], ['Felipe Vargas Cifuentes', 'II'], ['Camila Reyes Painemal', 'IC'],
            ['Gonzalo Sepúlveda Araya', 'TSD'], ['Valeria Henríquez Toro', 'AP'], ['Martín Cárcamo Uribe', 'IIA'],
            ['Catalina Aguilera Ríos', 'II'], ['Sebastián Lagos Ñancupil', 'AP'],
            // Docente que ya no trabaja en la sede: inactivo (no entra, conserva su historial).
            ['Rodrigo Leiva Saavedra', 'ISD', false],
            ['Jorge Catalán Ulloa', 'IAR'], ['Paula Gutiérrez Navarro', 'ELE'], ['Mauricio Llancaqueo Pérez', 'TAR'],
            ['Daniel Ortega Fierro', 'IES'], ['Verónica Salgado Muñoz', 'IAR'],
            ['Javiera Cofré Lagos', 'DDP'], ['Ignacio Antiqueo Rivas', 'ADV'], ['Lorena Vidal Santibáñez', 'DMP'],
            ['Tomás Villalobos Reyes', 'VDI'], ['Claudia Mansilla Oyarzo', 'DDW'],
        ])->map(fn ($t, $i) => User::updateOrCreate(
            ['email' => 'docente'.($i + 1).'@sgia.cl'],
            ['name' => $t[0], 'password' => $password, 'role' => User::ROLE_TEACHER, 'area' => $names[$t[1]], 'is_active' => $t[2] ?? true]
        )->setRelation('careerCode', $t[1]));

        $demo = User::where('email', config('sgia.seed_teacher_email'))->firstOrFail();
        $demo->update(['name' => config('sgia.seed_teacher_name'), 'area' => $names['II']]);

        return $teachers->push($demo->setRelation('careerCode', 'II'));
    }

    /** Segundo pañolero de Informática (turno tarde) y segunda directora. Devuelve el pañolero. */
    private function staff(string $password, Collection $careers): User
    {
        $panol = User::updateOrCreate(['email' => 'panol2@sgia.cl'], [
            'name' => 'Héctor Jara Morales', 'password' => $password, 'role' => User::ROLE_WAREHOUSE,
            'area' => Career::AREA_INFORMATICA, 'is_active' => true, 'storeroom_id' => Storeroom::default()->id,
        ]);
        $directora = User::updateOrCreate(['email' => 'director2@sgia.cl'], [
            'name' => 'Marcela Bustos Riquelme', 'password' => $password, 'role' => User::ROLE_DIRECTOR, 'area' => Career::AREA_INFORMATICA, 'is_active' => true,
        ]);
        $directora->careers()->syncWithoutDetaching([$careers['II'], $careers['IC']]);

        return $panol;
    }

    private function students(Collection $careers): Collection
    {
        $rows = [
            ['Matías Parra Lagos', 'IC'], ['Sofía Contreras Díaz', 'II'], ['Benjamín Navarro Silva', 'AP'], ['Valentina Ortiz Ruiz', 'ISD'],
            ['Joaquín Mella Soto', 'IC'], ['Antonia Vega Cid', 'AP'], ['Ignacio Carrasco Leal', 'TSD'], ['Francisca Neira Millar', 'II'],
            ['Tomás Painemal Huenchullán', 'IIA'], ['Javiera Alarcón Pino', 'AP'], ['Agustín Fuentealba Rivas', 'IAR'], ['Isidora Catalán Burgos', 'ELE'],
            ['Vicente Huaiquil Torres', 'TAR'], ['Florencia Arriagada Paz', 'IES'], ['Lucas Riquelme Espinoza', 'IAR'], ['Emilia Saavedra Cortés', 'ELE'],
            ['Diego Quilodrán Molina', 'TAR'], ['Martina Gallardo Opazo', 'DDP'], ['Cristóbal Yáñez Bravo', 'ADV'], ['Josefa Hidalgo Sanhueza', 'DMP'],
            ['Maximiliano Ulloa Vera', 'VDI'], ['Trinidad Bustamante Lillo', 'DDW'], ['Felipe Cayuqueo Antilef', 'PMT'], ['Renata Jofré Castillo', 'DDP'],
            ['Bastián Orellana Pérez', 'ISD'], ['Amanda Villagra Retamal', 'II'], ['Simón Toledo Garrido', 'IC'],
            // Egresados o retirados: inactivos.
            ['Paz Zúñiga Lobos', 'II', false], ['Nicolás Mardones Fica', 'IAR', false], ['Constanza Barra Vidal', 'DDW', false],
        ];

        return collect($rows)->map(function ($s, $i) use ($careers) {
            $body = (string) (20_300_000 + $i * 61_237);
            [$first, $last] = explode(' ', Str::lower(Str::ascii($s[0])));
            $student = Student::firstOrCreate(['rut' => $body.'-'.ChileanRut::checkDigit($body)], [
                'full_name' => $s[0], 'email' => "{$first}.{$last}@inacapmail.cl",
                'career_id' => $careers[$s[1]], 'registered_at' => now()->subDays(mt_rand(30, 400)),
            ]);
            if (! ($s[2] ?? true)) {
                $student->forceFill(['is_active' => false])->save();
            }

            return $student;
        })->filter(fn ($s) => $s->is_active)->values();
    }

    /**
     * Compras: el gasto del año por área (OC facturadas de enero a noviembre, con unidades e insumos ingresados), las
     * facturas y OC de prueba (prueba2 y prueba3 facturadas; prueba4 y prueba5 en camino), una OC anulada, el historial
     * de cotizaciones del flujo antiguo y las solicitudes de compra en cada etapa.
     */
    private function purchasing(User $admin, User $director, $suppliers, $products, $budgets): void
    {
        $purchases = app(PurchaseService::class);
        $intakes = app(InvoiceIntakeService::class);

        $price = fn (string $k) => (float) $products[$k]->reference_price;
        $lines = fn (array $l) => collect($l)->map(fn ($x) => [
            'product_id' => $products[$x[0]]->id, 'name' => $products[$x[0]]->name, 'quantity' => $x[1], 'unit_price' => $x[2] ?? $price($x[0]),
        ])->all();
        $makeOc = function (string $sup, string $budget, string $ref, string $expected, string $notes, array $l, ?int $daysAgo = null) use ($purchases, $suppliers, $budgets, $admin, $lines) {
            $p = $purchases->createReserved([
                'supplier_id' => $suppliers[$sup]->id, 'annual_budget_id' => $budgets[$budget]->id,
                'quotation_reference' => $ref, 'expected_at' => $expected, 'notes' => $notes, 'items' => $lines($l),
            ], $admin);
            if ($daysAgo !== null) {
                $p->forceFill(['created_at' => now()->subDays($daysAgo)])->saveQuietly();
            }

            return $p;
        };
        $confirm = function (Purchase $p, string $file, string $number, array $l, int $daysAgo) use ($intakes, $products, $price, $admin) {
            $intake = InvoiceIntake::create([
                'user_id' => $admin->id, 'annual_budget_id' => $p->annual_budget_id, 'purchase_id' => $p->id,
                'pdf_path' => $this->storeInvoiceFile($file, $number), 'document_number' => $number, 'status' => InvoiceIntake::STATUS_DRAFT,
                'raw_ocr_payload' => ['invoice_number' => $number, 'supplier_id' => $p->supplier_id, 'items' => [], 'ocr_available' => true],
            ]);
            // Los equipos entran como unidades nuevas en el cajón del producto (sin código de activo: se asigna después).
            $intakes->confirm($intake, $number, array_map(fn ($x) => [
                'product_id' => $products[$x[0]]->id, 'quantity' => $x[1], 'unit_price' => $x[2] ?? $price($x[0]),
            ] + ($products[$x[0]]->hasUnits() ? ['cajon_id' => $products[$x[0]]->cajon_id] : []), $l), $admin->id);
            $when = now()->subDays($daysAgo);
            $intake->forceFill(['created_at' => $when, 'updated_at' => $when, 'received_at' => $when])->saveQuietly();
            $p->refresh()->forceFill(['received_at' => $when])->saveQuietly();
            DB::table('budget_movements')->where('invoice_intake_id', $intake->id)->update(['created_at' => $when]);
        };

        // Gasto 2026 por área: [proveedor, carrera del presupuesto, cotización, notas, líneas, días atrás, factura].
        $year = [
            ['compintegral', 'II', 'CI-2026-014', 'Renovación de 12 puestos del laboratorio ALC1.', [['pc_dell', 12]], 320, '10211'],
            ['compintegral', 'II', 'CI-2026-031', 'Servidores para virtualización en ALINF.', [['servidor', 2]], 290, '10398'],
            ['compintegral', 'II', 'CI-2026-052', 'Notebooks para préstamo (aumento de matrícula).', [['notebook', 10]], 250, '10655'],
            ['redsur', 'ISD', 'RDS-0388', 'Switches y cable para el laboratorio de Networking.', [['switch', 4], ['utp', 300]], 215, '55120'],
            ['segurinet', 'IC', 'SN-2026-07', 'Firewalls para el laboratorio de ciberseguridad.', [['firewall', 2]], 180, '3302'],
            ['compintegral', 'II', 'CI-2026-088', 'Tablets para evaluaciones en sala.', [['tablet', 6]], 140, '11020'],
            ['redsur', 'TSD', 'RDS-0471', 'OTDR para el ramo de Fibra Óptica.', [['otdr', 1]], 110, '55471'],
            ['zenner', 'IAR', 'ZE-1188', 'Entrenadores PLC para el laboratorio DLPLC2.', [['plc', 4]], 300, '8421'],
            ['systelec', 'ELE', 'SY-2026-112', 'Osciloscopios para el laboratorio ALEE.', [['osciloscopio', 6]], 260, '19880'],
            ['zenner', 'IAR', 'ZE-1240', 'Brazos robóticos para Robótica.', [['brazo', 2]], 200, '8530'],
            ['electroplus', 'TAR', 'EP-0912', 'Contactores y borneras para los tableros de comandos.', [['contactores', 40], ['borneras', 300]], 150, '1032'],
            ['systelec', 'IES', 'SY-2026-201', 'Kits de visión artificial para Sistemas Embebidos.', [['jetson', 6]], 95, '20144'],
            ['electroplus', 'TAR', 'EP-1004', 'Variadores para la planta de control de procesos.', [['variador', 4]], 60, '1088'],
            ['compintegral', 'DDW', 'CI-2026-040', 'iMac para el laboratorio ALM1.', [['imac', 6]], 270, '10502'],
            ['graficasur', 'DDP', 'GS-0611', 'Tabletas digitalizadoras para Ilustración Digital.', [['tableta', 5]], 210, '7745'],
            ['graficasur', 'DDP', 'GS-0702', 'Cámaras para Fotografía Digital.', [['camara', 2]], 160, '7812'],
            ['compintegral', 'VDI', 'CI-2026-097', 'Visores de realidad virtual para Diseño Inmersivo.', [['vr', 4]], 100, '11240'],
            ['graficasur', 'DDW', 'GS-0790', 'Vinilo y tela para el segundo semestre.', [['vinilo', 20], ['tela', 60]], 45, '7901'],
        ];
        foreach ($year as [$sup, $budget, $ref, $notes, $l, $daysAgo, $number]) {
            $oc = $makeOc($sup, $budget, $ref, now()->subDays($daysAgo - 7)->toDateString(), $notes, $l, $daysAgo);
            $confirm($oc, "factura-{$number}.pdf", $number, $l, $daysAgo - 9);
        }

        // Facturas de prueba ya ingresadas (prueba2 y prueba3): stock ingresado, reserva liberada, presupuesto consumido.
        $oc2 = $makeOc('arbol', 'II', 'IP10909', now()->subDays(60)->toDateString(), 'Cartón para maquetas de Informática. Factura 208 Árbolvisual.', [['carton', 2]], 70);
        $confirm($oc2, 'prueba2.jpeg', '208', [['carton', 2]], 55);
        $oc3 = $makeOc('systelec', 'ISD', 'IP860', now()->subDays(40)->toDateString(), 'Equipos de protección personal para talleres. Factura 20050 Systelec.', [['guantes', 50], ['gafas', 20], ['cinta', 4]], 48);
        $confirm($oc3, 'prueba3.jpeg', '20050', [['guantes', 50], ['gafas', 20], ['cinta', 4]], 33);

        // OC de INACAP (prueba4 y prueba5) para Automatización: una en camino y otra recién emitida.
        $oc4 = $makeOc('zenner', 'IAR', 'IP8344', now()->addDays(14)->toDateString(), 'Cotización 9137. Garantía 12 meses. Para taller de automatización.', [['tarjeta', 1]], 12);
        $purchases->transition($oc4, Purchase::STATUS_IN_TRANSIT);
        $makeOc('microtec', 'IAR', 'IPN614947', now()->addDays(21)->toDateString(), 'Cotización 28042025. Válvula para la planta de control de nivel.', [['valvula', 1]], 3);

        // OC anulada (libera la reserva).
        $cancelled = $makeOc('redsur', 'ISD', 'RDS-0457', now()->subDays(10)->toDateString(), 'Conectores y cable UTP. Se anula: el proveedor no tenía stock.', [['utp', 300], ['rj45', 200]], 25);
        $purchases->cancel($cancelled, $admin);

        $this->quotations($admin, $suppliers, $products);
        $this->purchaseRequests($director, $suppliers, $products, $budgets);
    }

    /**
     * Solicitudes de compra del flujo nuevo, una por estado. Se arman directo en la BD (sin enviar correos).
     * Las cotizaciones y la OC tienen un PDF de muestra en el disco privado.
     */
    private function purchaseRequests(User $director, $suppliers, $products, $budgets): void
    {
        $budgetService = app(AnnualBudgetService::class);
        $intakes = app(InvoiceIntakeService::class);
        $pdf = "%PDF-1.4\n% Documento de demostración SGIA\n%%EOF\n";

        // [estado, presupuesto, notas, [[producto, cantidad]], áreas, [[proveedor, factor de precio]], índice elegido, días atrás, factura]
        $defs = [
            [PurchaseRequest::STATUS_DRAFT, 'ISD', 'Cable de consola para el laboratorio de Networking.', [['consola', 15]], [], [], null, 1],
            [PurchaseRequest::STATUS_APPROVED, 'II', 'Pasta térmica para la mantención de notebooks.', [['pasta', 20]], [], [], null, 3],
            [PurchaseRequest::STATUS_SENT, 'ISD', 'Conectores RJ45 y cable UTP para el semestre.', [['utp', 200], ['rj45', 150]], ['telecomunicaciones'], [], null, 6],
            [PurchaseRequest::STATUS_QUOTED, 'IC', 'Pendrives de arranque forense.', [['pendrive', 30]], ['ciberseguridad', 'informatica'], [['ciberlab', 1.15], ['compintegral', 1.1], ['systelec', 1.2]], 1, 9],
            // Factura 1 (prueba1.jpeg, Electroplus 1111): esta OC tiene sus mismos productos y precios; queda sin facturar.
            [PurchaseRequest::STATUS_ORDERED, 'AP', 'Pilas AAA y AA para multímetros y kits de laboratorio.', [['aaa', 20], ['aa', 30]], ['telecomunicaciones'], [['electroplus', 1.0], ['systelec', 0.97], ['microtec', 1.05]], 0, 14],
            [PurchaseRequest::STATUS_CANCELLED, 'ISD', 'Switches para ampliar el laboratorio (se posterga al próximo año).', [['switch', 4]], [], [], null, 20],
            [PurchaseRequest::STATUS_DRAFT, 'IC', 'Tarjetas microSD para el laboratorio forense (agotadas).', [['microsd', 25]], [], [], null, 0],
            [PurchaseRequest::STATUS_SENT, 'II', 'Cables HDMI y alcohol isopropílico para las salas de computación.', [['hdmi', 15], ['alcohol', 6]], ['informatica', 'diseno'], [], null, 4],
            [PurchaseRequest::STATUS_QUOTED, 'ISD', 'Canaletas y bridas para ordenar el cableado de ALNET.', [['canaleta', 40], ['bridas', 10]], ['telecomunicaciones'], [['redsur', 1.0], ['electroplus', 0.95], ['systelec', 1.08]], null, 8],
            // Ciclo completo: con OC y factura confirmada (queda «facturada», stock ingresado y presupuesto consumido).
            [PurchaseRequest::STATUS_ORDERED, 'ELE', 'Termocontraíble y estaño para el laboratorio de electrónica.', [['termo', 6], ['estano', 10]], ['telecomunicaciones'], [['systelec', 1.0], ['microtec', 0.98], ['electroplus', 1.06]], 0, 30, '7731'],
        ];

        foreach ($defs as $def) {
            [$status, $budget, $notes, $lines, $areas, $quotes, $selected, $daysAgo] = $def;
            $invoiceNumber = $def[8] ?? null;
            $when = now()->subDays($daysAgo);
            $approvedAt = $status === PurchaseRequest::STATUS_DRAFT ? null : $when->copy()->addHours(2);
            $request = PurchaseRequest::create([
                'code' => $this->codes->forPurchaseRequest(), 'status' => $status, 'annual_budget_id' => $budgets[$budget]->id,
                'notes' => $notes, 'created_by' => $director->id, 'updated_by' => $director->id,
                'approved_by' => $approvedAt ? $director->id : null, 'approved_at' => $approvedAt,
                'sent_at' => $areas === [] ? null : $when->copy()->addDay(),
            ]);
            $request->forceFill(['created_at' => $when])->saveQuietly();
            $items = collect($lines)->map(fn ($l) => $request->items()->create(['product_id' => $products[$l[0]]->id, 'quantity' => $l[1]]));

            foreach ($areas as $area) {
                $request->areas()->create(['area' => $area]);
            }
            if ($areas !== []) {
                foreach (Supplier::where('is_active', true)->inAreas($areas)->pluck('id') as $supplierId) {
                    $request->suppliers()->create(['supplier_id' => $supplierId, 'email_sent_at' => $when->copy()->addDay()]);
                }
            }

            $quotationIds = [];
            foreach ($quotes as $i => [$sup, $factor]) {
                $request->suppliers()->firstOrCreate(['supplier_id' => $suppliers[$sup]->id], ['email_sent_at' => $when->copy()->addDay()]);
                $path = "purchase-requests/quotations/demo-{$request->code}-{$sup}.pdf";
                Storage::disk('local')->put($path, $pdf);
                $prices = $items->map(fn ($item) => round($products->firstWhere('id', $item->product_id)->reference_price * $factor));
                $quotation = $request->quotations()->create([
                    'supplier_id' => $suppliers[$sup]->id, 'file_path' => $path, 'original_name' => "cotizacion-{$sup}.pdf",
                    'total' => $items->values()->sum(fn ($item, $k) => $prices[$k] * $item->quantity),
                    'received_at' => $when->copy()->addDays(2 + $i), 'uploaded_by' => $director->id,
                ]);
                foreach ($items->values() as $k => $item) {
                    $quotation->items()->create(['purchase_request_item_id' => $item->id, 'unit_price' => $prices[$k]]);
                }
                $quotationIds[] = $quotation->id;
            }

            if ($selected !== null) {
                $request->forceFill(['selected_quotation_id' => $quotationIds[$selected]])->saveQuietly();
            }

            if ($status !== PurchaseRequest::STATUS_ORDERED) {
                continue;
            }

            $chosen = $request->selectedQuotation()->with(['items', 'supplier'])->firstOrFail();
            $orderNumber = '4500'.str_pad((string) $request->id, 6, '0', STR_PAD_LEFT);
            $path = "purchase-requests/orders/demo-{$request->code}.pdf";
            Storage::disk('local')->put($path, $this->orderPdf($orderNumber, $request->code, $chosen->supplier, $items->map(fn ($item) => [
                $products->firstWhere('id', $item->product_id)->name,
                $item->quantity,
                (float) $chosen->items->firstWhere('purchase_request_item_id', $item->id)?->unit_price,
            ])->all()));
            $purchase = Purchase::create([
                'code' => Purchase::generateUniqueCode(), 'supplier_id' => $chosen->supplier_id, 'created_by' => $director->id,
                'annual_budget_id' => $request->annual_budget_id, 'purchase_request_id' => $request->id,
                'order_number' => $orderNumber, 'order_file_path' => $path,
                'status' => Purchase::STATUS_PENDING, 'quotation_reference' => $request->code, 'notes' => $notes,
                'total' => $chosen->total, 'expected_at' => now()->addDays(10)->toDateString(),
            ]);
            foreach ($items as $item) {
                $purchase->items()->create([
                    'product_id' => $item->product_id, 'name' => $products->firstWhere('id', $item->product_id)->name,
                    'quantity' => $item->quantity, 'unit_price' => $chosen->items->firstWhere('purchase_request_item_id', $item->id)?->unit_price,
                ]);
            }
            $budgetService->reserve($budgets[$budget]->refresh(), $chosen->total, $purchase, $director->id);

            if ($invoiceNumber !== null) {
                $intake = InvoiceIntake::create([
                    'user_id' => $director->id, 'annual_budget_id' => $purchase->annual_budget_id, 'purchase_id' => $purchase->id,
                    'pdf_path' => $this->storeInvoiceFile("factura-{$invoiceNumber}.pdf", $invoiceNumber), 'document_number' => $invoiceNumber,
                    'status' => InvoiceIntake::STATUS_DRAFT,
                    'raw_ocr_payload' => ['invoice_number' => $invoiceNumber, 'supplier_id' => $purchase->supplier_id, 'items' => [], 'ocr_available' => true],
                ]);
                $intakes->confirm($intake, $invoiceNumber, $purchase->items()->get()->map(fn ($it) => [
                    'product_id' => $it->product_id, 'quantity' => $it->quantity, 'unit_price' => (float) $it->unit_price,
                ])->all(), $director->id);
                $at = $when->copy()->addDays(12);
                $intake->forceFill(['created_at' => $at, 'updated_at' => $at, 'received_at' => $at])->saveQuietly();
                $purchase->refresh()->forceFill(['received_at' => $at])->saveQuietly();
            }
        }
    }

    /**
     * PDF de una orden de compra de demostración (en la realidad la OC se emite fuera del sistema y se sube).
     *
     * @param  list<array{string, int, float}>  $rows  [producto, cantidad, precio unitario]
     */
    private function orderPdf(string $orderNumber, string $requestCode, Supplier $supplier, array $rows): string
    {
        $money = fn (float $v) => '$'.number_format($v, 0, ',', '.');
        $lines = '';
        $total = 0.0;
        foreach ($rows as [$name, $qty, $price]) {
            $total += $qty * $price;
            $lines .= '<tr><td>'.e($name).'</td><td style="text-align:right">'.$qty.'</td>'
                .'<td style="text-align:right">'.$money($price).'</td><td style="text-align:right">'.$money($qty * $price).'</td></tr>';
        }

        $dompdf = new Dompdf;
        $dompdf->loadHtml('<html><body style="font-family: DejaVu Sans, sans-serif; font-size: 12px; padding: 32px;">'
            .'<p style="margin:0;color:#555">INACAP · Sede Temuco</p>'
            .'<h1 style="font-size: 20px; margin: 8px 0 4px;">Orden de compra N° '.e($orderNumber).'</h1>'
            .'<p style="margin:0 0 16px;color:#555">Solicitud '.e($requestCode).' · Fecha '.now()->format('d-m-Y').'</p>'
            .'<p style="margin:0"><strong>Proveedor:</strong> '.e($supplier->name).' · RUT '.e((string) $supplier->rut).'</p>'
            .'<table style="width:100%; border-collapse: collapse; margin-top: 16px;" border="1" cellpadding="6">'
            .'<tr style="background:#eee"><th style="text-align:left">Producto</th><th>Cantidad</th><th>Precio unitario</th><th>Subtotal</th></tr>'
            .$lines
            .'<tr><td colspan="3" style="text-align:right"><strong>Total neto</strong></td><td style="text-align:right"><strong>'.$money($total).'</strong></td></tr>'
            .'</table>'
            .'<p style="margin-top: 24px; color: #888; font-size: 10px;">Documento de demostración generado por SGIA.</p>'
            .'</body></html>');
        $dompdf->render();

        return (string) $dompdf->output();
    }

    /**
     * Guarda el archivo de una factura de demostración y devuelve su ruta. Usa `pruebas-facturas/{$file}` si existe
     * (no se versiona); si no, un PDF generado con DomPDF que dice que es de demostración.
     */
    private function storeInvoiceFile(string $file, string $number): string
    {
        $source = base_path("pruebas-facturas/{$file}");
        if (is_file($source)) {
            $path = 'invoice-intakes/'.basename($file);
            Storage::disk('local')->put($path, (string) file_get_contents($source));

            return $path;
        }

        $dompdf = new Dompdf;
        $dompdf->loadHtml('<html><body style="font-family: DejaVu Sans, sans-serif; padding: 40px;">'
            .'<h1 style="font-size: 22px;">Factura N° '.e($number).'</h1>'
            .'<p style="font-size: 14px; color: #555;">Documento de demostración de SGIA: reemplaza a la imagen original de la factura, que no está en el repositorio.</p>'
            .'</body></html>');
        $dompdf->render();
        $path = 'invoice-intakes/demo-factura-'.$number.'.pdf';
        Storage::disk('local')->put($path, (string) $dompdf->output());

        return $path;
    }

    /** Historial del flujo antiguo de cotizaciones (solo lectura). */
    private function quotations($admin, $suppliers, $products): void
    {
        $offers = [['redsur', 1.0], ['systelec', 0.97], ['compintegral', 1.05]];
        /** @var list<array{string, string, string, int, list<array{string, float}>}> $defs */
        $defs = [
            ['Reposición de pilas AAA', Quotation::STATUS_ACCEPTED, 'aaa', 40, [['electroplus', 1.0], ['systelec', 0.97], ['arbol', 1.05]]],
            ['Reposición de pilas AA', Quotation::STATUS_ACCEPTED, 'aa', 60, [['electroplus', 1.0], ['systelec', 0.97], ['arbol', 1.05]]],
            ['Reposición de guantes de seguridad', Quotation::STATUS_ACCEPTED, 'guantes', 30, [['electroplus', 1.0], ['systelec', 0.97], ['arbol', 1.05]]],
            ['Cable de consola para laboratorio de redes', Quotation::STATUS_PENDING, 'consola', 15, $offers],
            ['Pasta térmica para mantención de notebooks', Quotation::STATUS_PENDING, 'pasta', 20, $offers],
            ['Pendrives de arranque forense', Quotation::STATUS_REJECTED, 'pendrive', 40, [['ciberlab', 1.15], ['compintegral', 1.1], ['systelec', 1.2]]],
            ['Switches Catalyst para ampliar laboratorio', Quotation::STATUS_REJECTED, 'switch', 4, $offers],
        ];

        foreach ($defs as $i => [$title, $status, $key, $qty, $contacted]) {
            $product = $products[$key];
            $q = Quotation::create([
                'code' => Quotation::generateUniqueCode(), 'created_by' => $admin->id, 'status' => $status,
                'title' => $title, 'notes' => 'Solicitada por el Área de Informática y Ciberseguridad.',
                'expires_at' => now()->addDays(30 + $i)->toDateString(),
            ]);
            $q->forceFill(['created_at' => now()->subDays(200 - $i * 15)])->saveQuietly();
            $q->items()->create(['product_id' => $product->id, 'name' => $product->name, 'quantity' => $qty]);

            foreach ($contacted as [$sup, $factor]) {
                $responded = $status !== Quotation::STATUS_PENDING;
                $unit = round($product->reference_price * $factor);
                $contact = $q->suppliers()->create([
                    'supplier_id' => $suppliers[$sup]->id,
                    'status' => match ($status) {
                        Quotation::STATUS_ACCEPTED => QuotationSupplier::STATUS_ACCEPTED,
                        Quotation::STATUS_REJECTED => QuotationSupplier::STATUS_REJECTED,
                        default => QuotationSupplier::STATUS_PENDING,
                    },
                    'offer_total' => $responded ? $unit * $qty : null,
                    'responded_at' => $responded ? now()->subDays(190 - $i * 15) : null,
                ]);
                if ($responded) {
                    $contact->offerItems()->create(['product_id' => $product->id, 'requested_quantity' => $qty, 'offered_unit_price' => $unit]);
                }
            }
        }
    }

    /**
     * 240 préstamos de los últimos 6 meses en los tres pañoles, con el material de cada pañol: en cola, en proceso,
     * abiertos, atrasados, devueltos y rechazados; presenciales (docente o alumno) y remotos.
     */
    private function loans(Collection $teachers, Collection $students, Collection $careers, User $panol2): void
    {
        $careerStoreroom = Career::pluck('storeroom_id', 'code');
        $storerooms = Storeroom::pluck('id', 'code');
        $panoleros = [
            $storerooms[Storeroom::DEFAULT_CODE] => collect([User::where('email', 'panol@sgia.cl')->firstOrFail(), $panol2]),
            $storerooms['PAN-AUT'] => collect([User::where('email', 'panol.automatizacion@sgia.cl')->firstOrFail()]),
            $storerooms['PAN-DIS'] => collect([User::where('email', 'panol.diseno@sgia.cl')->firstOrFail()]),
        ];
        // Material prestable y laboratorios de cada pañol.
        $loanable = Product::with('location')->where('is_active', true)->whereNotIn('type', [Product::TYPE_SCALE_MODEL])
            ->where(fn ($q) => $q->where('type', '!=', Product::TYPE_SUPPLY)->orWhere('quantity', '>', 0))
            ->whereNotIn('id', [$this->products['tarjeta']->id, $this->products['valvula']->id])
            ->get()->groupBy(fn (Product $p) => $p->location?->storeroom_id);
        $rooms = Location::whereNotNull('storeroom_id')->where('tipo', '!=', Location::TIPO_PANOL)->get()->groupBy('storeroom_id');
        $blocks = [['08:30', '10:00', 'Bloque 1-2'], ['10:15', '11:45', 'Bloque 3-4'], ['14:00', '15:30', 'Bloque 5-6'], ['15:45', '17:15', 'Bloque 7-8']];
        $busy = [];
        $active = $teachers->filter(fn ($t) => $t->is_active)->values();
        $demoTeacher = $teachers->firstWhere('email', config('sgia.seed_teacher_email'));

        for ($i = 1; $i <= 240; $i++) {
            // Las 4 primeras, de la cuenta de presentación; 5 solicitudes fijas en la cola; ~15 en los últimos 5 días;
            // 3 atrasadas fijas (hace 7, 9 y 11 días); el resto, en los últimos 6 meses.
            $day = match (true) {
                $i <= 4 => now()->subDays($i - 1),
                $i <= 9 => now()->subDays(($i - 5) % 2),
                $i <= 24 => now()->subDays(mt_rand(0, 5)),
                $i <= 27 => now()->subDays(7 + ($i - 25) * 2),
                default => now()->subDays(mt_rand(0, 180)),
            };
            $forcedLate = $i >= 25 && $i <= 27;
            $forcedPending = $i >= 5 && $i <= 9;
            if ($day->isWeekend()) {
                $day = $day->previousWeekday();
            }
            $day = $day->startOfDay();
            $recent = $day->gte(now()->subDays(3));
            $teacher = $i <= 4 || $forcedLate ? $demoTeacher : ($recent ? $active->random() : $teachers->random());
            $career = $teacher->careerCode;
            $storeroomId = $careerStoreroom[$career];
            $roll = mt_rand(1, 100);
            $status = $i <= 4
                ? [Loan::STATUS_PENDING, Loan::STATUS_IN_PROGRESS, Loan::STATUS_PROCESSED, Loan::STATUS_REJECTED][$i - 1]
                : ($forcedPending ? Loan::STATUS_PENDING : ($recent
                    ? [Loan::STATUS_PENDING, Loan::STATUS_IN_PROGRESS, Loan::STATUS_PROCESSED][$roll % 3]
                    : ($roll <= 90 || $forcedLate ? Loan::STATUS_PROCESSED : Loan::STATUS_REJECTED)));
            $open = $status === Loan::STATUS_PROCESSED && ($recent || $forcedLate);
            $panolero = $panoleros[$storeroomId]->random();
            $due = $open && $recent ? now()->startOfDay()->addDays(mt_rand(0, 3)) : $day->copy()->addDays(mt_rand(0, 3));
            $returned = $status === Loan::STATUS_PROCESSED && ! $open ? $due->copy()->setTime(mt_rand(15, 18), mt_rand(0, 59)) : null;
            [$start, $end, $block] = $blocks[array_rand($blocks)];
            // En el mostrador se entrega en el acto: solo los préstamos procesados pueden ser presenciales.
            $direct = $status === Loan::STATUS_PROCESSED && mt_rand(1, 100) <= 45;
            $student = $direct && mt_rand(0, 1) ? $students->random() : null;
            $room = $rooms[$storeroomId]->random();

            $loan = Loan::create([
                'code' => Loan::generateUniqueCode($direct ? Loan::TYPE_DIRECT : Loan::TYPE_REMOTE),
                'type' => $direct ? Loan::TYPE_DIRECT : Loan::TYPE_REMOTE, 'storeroom_id' => $storeroomId,
                'requested_by' => $teacher->id, 'borrower_name' => $student->full_name ?? $teacher->name,
                'borrower_document' => $student?->rut, 'student_id' => $student?->id,
                'subject' => self::SUBJECTS[$career][array_rand(self::SUBJECTS[$career])], 'career_id' => $careers[$career],
                'location_id' => $room->id, 'room' => $room->nombre, 'start_time' => $start, 'end_time' => $end, 'time_block' => $block,
                'loan_date' => $day->toDateString(), 'due_date' => $due->toDateString(), 'status' => $status,
                'rejection_reason' => $status === Loan::STATUS_REJECTED ? 'Material reservado para otra sección en el mismo bloque.' : null,
                'approved_by' => $status === Loan::STATUS_PENDING ? null : $panolero->id,
                'approved_at' => $status === Loan::STATUS_PENDING ? null : $day->copy()->setTime(8, 0),
                'processed_by' => $status === Loan::STATUS_PROCESSED ? $panolero->id : null,
                'processed_at' => $status === Loan::STATUS_PROCESSED ? $day->copy()->setTime(8, 20) : null,
                'returned_at' => $returned, 'returned_by' => $returned ? $panolero->id : null,
                'return_notes' => $returned && mt_rand(1, 10) === 1 ? 'Se devuelve con un cable faltante.' : null,
            ]);
            $loan->forceFill(['created_at' => $day->copy()->subDay(), 'updated_at' => $returned ?? $day])->saveQuietly();

            foreach ($loanable[$storeroomId]->random(mt_rand(1, 3)) as $p) {
                $qty = $p->type === Product::TYPE_SUPPLY ? mt_rand(1, 5) : 1;
                $item = LoanItem::create([
                    'loan_id' => $loan->id, 'product_id' => $p->id, 'name' => $p->name, 'quantity' => $qty,
                    'delivered_quantity' => $status === Loan::STATUS_PROCESSED ? $qty : 0,
                    'returned_quantity' => $returned ? $qty : 0, 'returned_at' => $returned,
                    'return_condition' => $returned ? ['bueno', 'bueno', 'bueno', 'bueno', 'regular', 'danado'][mt_rand(0, 5)] : null,
                ]);

                // Insumo aún prestado: fuera del pañol, como lo deja LoanService al entregar.
                if ($open && $p->type === Product::TYPE_SUPPLY) {
                    Product::whereKey($p->id)->where('quantity', '>=', $qty)->decrement('quantity', $qty);
                }

                if ($status === Loan::STATUS_PROCESSED && $p->hasUnits()) {
                    $unit = EquipmentUnit::where('product_id', $p->id)->where('status', EquipmentUnit::STATUS_AVAILABLE)
                        ->inStoreroom($storeroomId)->whereNotIn('id', $busy)->inRandomOrder()->first();
                    if ($unit) {
                        DB::table('loan_item_units')->insert([
                            'loan_item_id' => $item->id, 'equipment_unit_id' => $unit->id,
                            'returned_at' => $returned, 'return_condition' => $item->return_condition,
                            'created_at' => $day, 'updated_at' => $day,
                        ]);
                        if ($open) {
                            $busy[] = $unit->id;
                            $unit->update(['status' => EquipmentUnit::STATUS_ON_LOAN]);
                        }
                    }
                }
            }
        }

        foreach (Product::where('type', '!=', Product::TYPE_SUPPLY)->get() as $p) {
            $this->units->syncProductCounters($p);
        }
    }

    /** ~32 mantenciones al azar de los últimos 6 meses: en curso, anuladas, en baja, próximas y vencidas. */
    private function maintenance(User $panolero, $suppliers): void
    {
        $notes = [
            MaintenanceRecord::TYPE_PREVENTIVE => 'Limpieza, revisión de conectores y prueba de funcionamiento.',
            MaintenanceRecord::TYPE_CORRECTIVE => 'Reemplazo de componente dañado y prueba posterior a la reparación.',
            MaintenanceRecord::TYPE_CALIBRATION => 'Calibración contra patrón con certificado.',
        ];
        $picked = EquipmentUnit::where('status', EquipmentUnit::STATUS_AVAILABLE)->inStoreroom(Storeroom::default()->id)->inRandomOrder()->limit(32)->get();
        $workshops = ['microtec', 'systelec', 'compintegral'];

        foreach ($picked as $k => $u) {
            $type = MaintenanceRecord::TYPES[$k % 3];
            $external = $type === MaintenanceRecord::TYPE_CALIBRATION || $k % 5 === 0;
            // 0-4 en curso, 5-6 anuladas, 7-8 terminan en baja, el resto operativas.
            $status = match (true) {
                $k <= 4 => MaintenanceRecord::STATUS_IN_PROGRESS,
                $k <= 6 => MaintenanceRecord::STATUS_CANCELLED,
                default => MaintenanceRecord::STATUS_FINISHED,
            };
            $writeOff = $k === 7 || $k === 8;
            $done = $status === MaintenanceRecord::STATUS_FINISHED;
            $start = $k <= 4 ? now()->subDays(mt_rand(1, 12)) : now()->subDays(mt_rand(4, 170));
            MaintenanceRecord::create([
                'equipment_unit_id' => $u->id, 'responsible_id' => $panolero->id,
                'maintenance_type' => $writeOff ? MaintenanceRecord::TYPE_CORRECTIVE : $type,
                'execution_mode' => $external ? MaintenanceRecord::MODE_EXTERNAL : MaintenanceRecord::MODE_OWN,
                'external_supplier_id' => $external ? $suppliers[$workshops[$k % 3]]->id : null,
                'repair_cost' => $external && $status !== MaintenanceRecord::STATUS_CANCELLED ? mt_rand(18, 95) * 1000 : 0,
                'spare_parts_used' => $type === MaintenanceRecord::TYPE_CORRECTIVE ? 'Repuestos según diagnóstico' : null,
                'technical_notes' => match (true) {
                    $writeOff => 'Daño irreparable: el costo de reparación supera el valor del equipo. Se da de baja.',
                    $status === MaintenanceRecord::STATUS_CANCELLED => 'Se anula: el equipo se reemplazó por garantía antes de la revisión.',
                    default => $notes[$type],
                },
                'status' => $status,
                'result' => $done ? ($writeOff ? MaintenanceRecord::RESULT_WRITE_OFF : MaintenanceRecord::RESULT_OPERATIONAL) : null,
                'started_at' => $start, 'finished_at' => $done ? $start->copy()->addDays(mt_rand(1, 5)) : null,
                'created_by' => $panolero->id,
            ]);
            if ($writeOff) {
                $u->update(['status' => EquipmentUnit::STATUS_WRITTEN_OFF]);
            } elseif ($done) {
                $next = match ($k % 6) {
                    0 => now()->addDays(mt_rand(1, 7)),
                    1 => now()->subDays(mt_rand(3, 20)),
                    default => $start->copy()->addMonths(6),
                };
                $u->forceFill(['last_maintenance_at' => $start, 'next_maintenance_at' => $next])->save();
            } elseif ($status === MaintenanceRecord::STATUS_IN_PROGRESS) {
                $u->update(['status' => EquipmentUnit::STATUS_IN_REPAIR]);
            }
        }

        foreach (Product::where('type', '!=', Product::TYPE_SUPPLY)->get() as $p) {
            $this->units->syncProductCounters($p);
        }
        // Alertas de stock reales para los insumos cerca o bajo el mínimo.
        foreach (Product::where('type', Product::TYPE_SUPPLY)->whereRaw('quantity <= stock_minimo + 5')->where('quantity', '>', 0)->get() as $p) {
            app(StockAlertService::class)->checkStock($p);
        }
    }

    /** Informes de novedades de las tres áreas, en todos los estados (algunos anteriores al formulario). */
    private function incidents(Collection $teachers, $products): void
    {
        // [equipo, título, descripción, gravedad, estado, tipo de solicitud]
        /** @var list<array{string, string, string, string, string, string}> $cases */
        $cases = [
            ['router', 'Router sin respuesta por consola', 'El equipo enciende pero no responde por el puerto de consola; se probó con dos cables.', 'media', 'en_revision', 'falla'],
            ['osciloscopio', 'Canal 2 con lectura inestable', 'La señal del canal 2 fluctúa aun con la sonda en cortocircuito.', 'media', 'en_reparacion', 'falla'],
            ['notebook', 'Batería no carga', 'El notebook solo funciona conectado a la red eléctrica.', 'leve', 'reportado', 'falla'],
            ['proyector_portatil', 'Lámpara con poca luminosidad', 'La imagen se ve muy tenue en la sala de computación. Se solicita mantención.', 'leve', 'reportado', 'mantencion'],
            ['multimetro', 'Pantalla con segmentos apagados', 'Faltan segmentos en el display; las lecturas son ilegibles.', 'media', 'resuelto', 'falla'],
            ['switch', 'Puertos 13 al 16 sin enlace', 'Los puertos no levantan enlace con ningún cable.', 'critica', 'en_revision', 'falla'],
            ['pineapple', 'Falla al iniciar el firmware', 'El dispositivo queda en bucle de arranque.', 'critica', 'en_reparacion', 'falla'],
            ['esp32', 'Kit incompleto: falta cable USB', 'Se necesita reponer el cable micro-USB de dos kits.', 'leve', 'resuelto', 'reposicion'],
            ['raspberry', 'Tarjeta microSD corrupta', 'No arranca el sistema; se reinstaló sin éxito.', 'media', 'descartado', 'falla'],
            ['fuente', 'Perilla de voltaje con juego', 'El ajuste de voltaje salta entre valores.', 'media', 'reportado', 'mantencion'],
            ['maq_lan', 'Faltan patch cords en la maqueta', 'La maqueta fue devuelta sin tres cables de conexión.', 'leve', 'reportado', 'reposicion'],
            ['kit_red', 'Cuchilla de la crimpadora desgastada', 'Ya no corta bien el cable UTP.', 'leve', 'resuelto', 'mantencion'],
            ['ap', 'Access point se reinicia solo', 'Se cae la red inalámbrica del laboratorio cada 20 minutos aproximadamente.', 'media', 'en_revision', 'falla'],
            ['firewall', 'Licencia de firmas vencida', 'No se pueden actualizar las firmas del IPS para la clase de hardening.', 'media', 'reportado', 'mantencion'],
            ['camara_ip', 'Imagen nocturna en blanco', 'El infrarrojo no enciende; la grabación nocturna sale en blanco.', 'leve', 'reparado', 'falla'],
            ['tablet', 'Pantalla trizada', 'La tablet volvió de préstamo con la pantalla trizada en una esquina.', 'media', 'en_reparacion', 'falla'],
            ['ups', 'Batería hinchada', 'La UPS emite pitidos y la batería está deformada. Se retira de uso por seguridad.', 'critica', 'dado_de_baja', 'falla'],
            ['cautin', 'Punta del cautín oxidada', 'No toma temperatura de trabajo; se necesitan puntas de repuesto.', 'leve', 'resuelto', 'reposicion'],
            ['impresora3d', 'Boquilla obstruida', 'La impresora no extruye filamento desde la última clase.', 'media', 'reparado', 'mantencion'],
            ['plc', 'Entrada digital I0.3 no responde', 'El LED de la entrada no enciende al activar el pulsador del maletín.', 'media', 'en_revision', 'falla'],
            ['brazo', 'Brazo pierde la posición de origen', 'Después de varios movimientos el brazo no vuelve al home.', 'media', 'reportado', 'mantencion'],
            ['coser', 'Máquina salta puntadas', 'La máquina recta salta puntadas con tela gruesa.', 'leve', 'en_reparacion', 'falla'],
            ['cintiq', 'Lápiz sin presión', 'El lápiz de la Cintiq no detecta niveles de presión.', 'leve', 'reportado', 'falla'],
            ['maq_iot', 'Sensor de movimiento sin lectura', 'El sensor PIR de la maqueta no detecta presencia.', 'media', 'en_reparacion', 'falla'],
            ['certificador', 'Certificador sin calibración vigente', 'El certificado de calibración venció el mes pasado.', 'media', 'reportado', 'mantencion'],
            ['nas', 'Disco 2 con sectores defectuosos', 'El NAS avisa SMART crítico en el disco de la bahía 2.', 'critica', 'reportado', 'falla'],
            ['switch', 'Ventilador ruidoso', 'El ventilador del switch del rack 2 hace mucho ruido.', 'leve', 'descartado', 'mantencion'],
        ];
        $statusMap = ['descartado' => IncidentReport::STATUS_DISMISSED];

        foreach ($cases as $i => [$key, $title, $desc, $severity, $status, $request]) {
            $product = $products[$key];
            // 1 de cada 6 es de la cuenta de presentación (su «Mis informes» nunca queda vacío).
            $teacher = $i % 6 === 0 ? $teachers->firstWhere('email', config('sgia.seed_teacher_email')) : $teachers->random();
            $at = now()->subDays(mt_rand(1, 90));
            $report = IncidentReport::create([
                'product_id' => $product->id,
                'equipment_unit_id' => EquipmentUnit::where('product_id', $product->id)->value('id'),
                'request_type' => $request, 'code' => IncidentReport::generateUniqueCode(),
                'reported_by' => $teacher->id, 'teacher_name' => $teacher->name,
                'title' => $title, 'description' => $desc, 'severity' => $severity,
                'status' => $statusMap[$status] ?? $status,
                'subject' => 'Clase práctica', 'report_date' => $at->toDateString(),
                'location_id' => $product->location_id,
                // `reparado` y `dado_de_baja` solo existen en informes anteriores al formulario (sin `problems`).
                'problems' => in_array($status, ['reparado', 'dado_de_baja'], true) ? null : [['type' => [IncidentReport::PROBLEM_EQUIPMENT_FAILURE, IncidentReport::PROBLEM_MISSING_SUPPLIES, IncidentReport::PROBLEM_OTHER][$request === 'reposicion' ? 1 : ($request === 'mantencion' ? 2 : 0)], 'description' => $desc]],
                'suggestion' => $request === 'falla' ? 'Revisar el equipo antes de la próxima clase.' : null,
            ]);
            $report->forceFill(['created_at' => $at, 'updated_at' => $at])->saveQuietly();
        }
    }

    /** Panel de Analítica armado para los directores (con el mismo servicio que usa la API). */
    private function dashboards(): void
    {
        $charts = app(UserChartService::class);
        $panels = [
            config('sgia.seed_director_email') => ['loans_trend', 'loans_by_status', 'usage_by_career', 'top_supplies', 'maintenance_by_type'],
            'director2@sgia.cl' => ['loans_by_subject', 'equipment_by_condition', 'alerts_by_criticality'],
            'director.automatizacion@sgia.cl' => ['loans_trend', 'equipment_by_condition', 'maintenance_by_type'],
        ];
        foreach ($panels as $email => $codes) {
            $user = User::where('email', $email)->firstOrFail();
            foreach ($codes as $code) {
                $charts->create($user, ['chart_template_id' => ChartTemplate::where('code', $code)->value('id')]);
            }
        }
    }

    /**
     * Accesos de los últimos 6 días para Monitoreo (AD-01, ventana de 7 días): inicios de sesión de cada usuario activo,
     * claves mal escritas, un docente inactivo intentando entrar y una ráfaga bloqueada desde una IP externa.
     */
    private function access(Collection $teachers): void
    {
        $agents = [
            'web' => ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36',
                'Mozilla/5.0 (X11; Linux x86_64; rv:133.0) Gecko/20100101 Firefox/133.0'],
            'mobile' => ['SGIA/1.0 (Android 14; Samsung SM-A546E)', 'SGIA/1.0 (iOS 18.1; iPhone14,5)'],
        ];
        $at = fn () => now()->subDays(mt_rand(0, 5))->setTime(mt_rand(8, 20), mt_rand(0, 59));

        foreach (User::where('is_active', true)->get() as $user) {
            $device = $user->role === User::ROLE_TEACHER && mt_rand(1, 10) <= 7 ? 'mobile' : 'web';
            $last = null;
            for ($n = mt_rand(2, 9); $n > 0; $n--) {
                $when = $at();
                LoginRecord::create([
                    'user_id' => $user->id, 'device_type' => $device, 'user_agent' => $agents[$device][mt_rand(0, 1)],
                    'ip_address' => '10.20.'.mt_rand(1, 30).'.'.mt_rand(2, 250), 'logged_in_at' => $when,
                ]);
                $last = $last === null || $when->gt($last) ? $when : $last;
            }
            $user->forceFill(['last_login_at' => $last])->saveQuietly();
        }

        $fail = fn (string $email, string $reason, string $ip, ?User $user = null) => FailedLogin::create([
            'email' => $email, 'user_id' => $user?->id, 'reason' => $reason, 'ip_address' => $ip,
            'user_agent' => $agents['web'][0], 'attempted_at' => $at(),
        ]);
        foreach (User::where('is_active', true)->inRandomOrder()->limit(8)->get() as $user) {
            $fail($user->email, FailedLogin::REASON_INVALID_CREDENTIALS, '10.20.'.mt_rand(1, 30).'.'.mt_rand(2, 250), $user);
        }
        foreach (['admin@sgia.com', 'director@inacap.cl', 'panolero@sgia.cl'] as $typo) {
            $fail($typo, FailedLogin::REASON_INVALID_CREDENTIALS, '10.20.4.'.mt_rand(2, 250));
        }
        if ($inactive = $teachers->firstWhere('is_active', false)) {
            foreach (range(1, 3) as $_) {
                $fail($inactive->email, FailedLogin::REASON_INACTIVE, '10.20.12.87', $inactive);
            }
        }
        // Ráfaga contra la cuenta de administración desde fuera de la red de la sede.
        $burst = now()->subDays(2)->setTime(3, 14);
        foreach (range(0, 11) as $k) {
            FailedLogin::create([
                'email' => 'admin@sgia.cl', 'user_id' => $this->admin,
                'reason' => $k < 5 ? FailedLogin::REASON_INVALID_CREDENTIALS : FailedLogin::REASON_THROTTLED,
                'ip_address' => '190.163.45.12', 'user_agent' => 'python-requests/2.32.3', 'attempted_at' => $burst->copy()->addSeconds($k * 7),
            ]);
        }
    }

    /**
     * Préstamos y devoluciones del pañol de Informática, un caso por situación, por LoanService (checkout y checkin)
     * como en el mostrador: alumno con préstamo abierto y su informe (ingresado por el pañol a su nombre) o sin informe,
     * la cuenta de presentación con 3 equipos (uno es una maqueta con sus piezas) y un informe completo, devolución
     * parcial, completa (buena, regular e insumo), a mantención con el informe ligado, extraviada e insumo dañado.
     */
    private function loanCases(User $panolero, Collection $teachers, Collection $students, $products, $locations, $careers): void
    {
        $service = app(LoanService::class);
        $room = $locations['ALNET'];
        $teacher = fn (string $email) => $teachers->firstWhere('email', $email);
        $student = fn (Student $s) => ['student_id' => $s->id, 'borrower_name' => $s->full_name];
        $free = fn (string $key, int $n) => EquipmentUnit::where('product_id', $products[$key]->id)
            ->where('status', EquipmentUnit::STATUS_AVAILABLE)->orderBy('id')->limit($n)->pluck('id')->all();
        $item = fn (string $key, int $qty = 1) => ['product_id' => $products[$key]->id, 'quantity' => $qty]
            + ($products[$key]->hasUnits() ? ['unit_ids' => $free($key, $qty)] : []);

        $checkout = function (array $borrower, string $subject, string $career, array $items, int $daysAgo, int $dueIn, ?User $requester = null) use ($service, $panolero, $room, $careers): Loan {
            $day = now()->subDays($daysAgo)->setTime(10, 15);
            $loan = $service->checkout($borrower + [
                'subject' => $subject, 'career_id' => $careers[$career], 'room' => $room->nombre, 'time_block' => 'Bloque 3-4',
                'loan_date' => $day->toDateString(), 'due_date' => now()->addDays($dueIn)->toDateString(), 'items' => $items,
            ], $panolero);
            $loan->forceFill([
                'requested_by' => $requester?->id, 'location_id' => $room->id, 'start_time' => '10:15', 'end_time' => '11:45',
                'processed_at' => $day, 'created_at' => $day,
            ])->saveQuietly();

            return $loan->load('items.units');
        };

        // Fila de devolución: unidades con su cajón (bueno/regular/dañado) o sin cajón (extraviado o a mantención).
        $row = function (Loan $loan, string $key, string $condition, array $extra = [], ?int $only = null) use ($products): array {
            $item = $loan->items->firstWhere('product_id', $products[$key]->id);
            $noCajon = $condition === 'extraviado' || ($extra['send_to_maintenance'] ?? false);
            if (! $products[$key]->hasUnits()) {
                return ['item_id' => $item->id, 'condition' => $condition] + ($noCajon ? [] : ['cajon_id' => $products[$key]->cajon_id]);
            }
            $units = $only === null ? $item->units : $item->units->take($only);

            return ['item_id' => $item->id, 'condition' => $condition, 'units' => $units->map(fn ($u) => ['id' => $u->id]
                + ($noCajon ? [] : ['cajon_id' => $u->cajon_id])
                + (isset($extra['notes']) ? ['notes' => $extra['notes']] : []))->values()->all()] + array_diff_key($extra, ['notes' => true]);
        };
        $checkin = function (Loan $loan, array $rows, int $daysAgo, ?string $notes = null) use ($service, $panolero): void {
            $service->checkin(['loan_id' => $loan->id, 'items' => $rows, 'general_notes' => $notes], $panolero);
            $at = now()->subDays($daysAgo)->setTime(17, 10);
            $loan->refresh();
            $loan->forceFill(['returned_at' => $loan->returned_at ? $at : null, 'updated_at' => $at])->saveQuietly();
            DB::table('loan_item_units')->whereIn('loan_item_id', $loan->items()->pluck('id'))->whereNotNull('returned_at')->update(['returned_at' => $at]);
        };

        [$s1, $s2, $s3, $s4] = $students->take(4)->values()->all();
        $lab = $locations['ALINF'];
        $sala = $locations['ALC1'];

        // 1. Alumno con préstamo abierto y un informe que el pañol ingresó a su nombre: la devolución lo avisa.
        $l1 = $checkout($student($s1), 'Hacking Ético', 'IC', [$item('raspberry')], 0, 0);
        $this->formReport($panolero, [
            'teacher_name' => $s1->full_name, 'subject' => 'Hacking Ético', 'location_id' => $lab->id,
            'product_id' => $products['raspberry']->id, 'equipment_unit_id' => $l1->items[0]->units[0]->id,
            'problems' => [['type' => IncidentReport::PROBLEM_EQUIPMENT_FAILURE, 'description' => 'La Raspberry se reinicia sola al conectar el adaptador Wi-Fi.']],
        ]);

        // 2. Alumno con préstamo abierto sin informe: la devolución ofrece «Registrar informe».
        $checkout($student($s2), 'Infraestructura de TI', 'II', [$item('proyector_portatil'), $item('hdmi', 2)], 0, 1);

        // 3. Cuenta de presentación: 3 equipos abiertos (uno es una maqueta con sus piezas) y un informe completo.
        $demo = $teacher(config('sgia.seed_teacher_email'));
        $l3 = $checkout(['borrower_name' => $demo->name], 'Infraestructura de TI', 'II', [$item('notebook'), $item('nas'), $item('maq_fibra')], 0, 2, $demo);
        $photo = 'incidents/evidence/demo-'.Str::uuid().'.png';
        Storage::disk('local')->put($photo, $this->png('Foto: teclado del notebook', [236, 240, 245], 480, 320));
        $attachment = 'incidents/attachments/demo-'.Str::uuid().'.pdf';
        Storage::disk('local')->put($attachment, $this->demoPdf('Diagnóstico del notebook', 'Prueba de batería y teclado hecha en clase.'));
        $this->formReport($demo, [
            'subject' => 'Infraestructura de TI', 'location_id' => $sala->id,
            'product_id' => $products['notebook']->id, 'equipment_unit_id' => $l3->items->firstWhere('product_id', $products['notebook']->id)->units[0]->id,
            'problems' => [
                ['type' => IncidentReport::PROBLEM_EQUIPMENT_FAILURE, 'description' => 'La batería no carga y el teclado tiene teclas sueltas.'],
                ['type' => IncidentReport::PROBLEM_MISSING_EQUIPMENT, 'description' => 'Faltó un cargador para el segundo grupo.'],
                ['type' => IncidentReport::PROBLEM_MISSING_SUPPLIES, 'description' => 'No había pasta térmica para la práctica de mantención.'],
                ['type' => IncidentReport::PROBLEM_OTHER, 'description' => 'La sala estaba sin proyector disponible.'],
            ],
            'suggestion' => 'Revisar el notebook antes del próximo préstamo y reponer la pasta térmica.',
            'evidence_photo_path' => $photo, 'attachment' => $attachment, 'attachment_original_name' => 'diagnostico-notebook.pdf',
        ]);

        // 4. Devolución parcial: 2 cámaras IP, vuelve 1 (la otra sigue prestada).
        $l4 = $checkout($student($s3), 'Ciberseguridad Aplicada', 'IC', [$item('camara_ip', 2)], 1, 0);
        $checkin($l4, [$row($l4, 'camara_ip', 'bueno', [], 1)], 0);

        // 5. Devuelto completo: una unidad buena, otra regular y un insumo.
        $t1 = $teacher('docente1@sgia.cl');
        $l5 = $checkout(['borrower_name' => $t1->name], 'Redes de Computadores', 'ISD', [$item('ap'), $item('certificador'), $item('utp', 10)], 6, -5, $t1);
        $checkin($l5, [$row($l5, 'ap', 'bueno'), $row($l5, 'certificador', 'regular'), $row($l5, 'utp', 'bueno')], 5, 'El certificador vuelve con la tapa de pilas suelta.');

        // 6. Devuelta dañada y enviada a mantención: la mantención queda ligada al informe del docente.
        $t2 = $teacher('docente2@sgia.cl');
        $l6 = $checkout(['borrower_name' => $t2->name], 'Administración de Sistemas', 'II', [$item('tablet')], 3, -2, $t2);
        $this->formReport($t2, [
            'subject' => 'Administración de Sistemas', 'location_id' => $sala->id,
            'product_id' => $products['tablet']->id, 'equipment_unit_id' => $l6->items[0]->units[0]->id,
            'problems' => [['type' => IncidentReport::PROBLEM_EQUIPMENT_FAILURE, 'description' => 'Se cayó de la mesa y la pantalla quedó trizada.']],
            'suggestion' => 'Cambiar el panel antes de volver a prestarla.',
        ]);
        $checkin($l6, [$row($l6, 'tablet', 'dañado', ['send_to_maintenance' => true, 'notes' => 'Pantalla trizada en la esquina inferior; se cotiza el cambio de panel.'])], 2);

        // 7. Extraviados: la unidad queda dada de baja y el insumo suma a lo perdido.
        $l7 = $checkout($student($s4), 'Cableado Estructurado', 'ISD', [$item('kit_red'), $item('rj45', 20)], 9, -8);
        $checkin($l7, [$row($l7, 'kit_red', 'extraviado'), $row($l7, 'rj45', 'extraviado')], 8, 'El alumno informa que perdió el kit y los conectores en la salida a terreno.');

        // 8. Insumo devuelto dañado: suma a «en reparación» del insumo.
        $t3 = $teacher('docente3@sgia.cl');
        $l8 = $checkout(['borrower_name' => $t3->name], 'Análisis Forense', 'IC', [$item('pendrive', 2)], 4, -3, $t3);
        $checkin($l8, [$row($l8, 'pendrive', 'dañado')], 3);
    }

    /**
     * Mantenciones por MaintenanceRecordService, un caso por valor: en curso propia, externa y ligada a un informe;
     * finalizada operativa con todo el checklist (REV-C aplica) y sin REV-C; finalizada en baja; anulada; fichas en
     * papel (propia y externa con OC) y un documento de cada tipo con vigencia vencida, vigente y sin vigencia.
     */
    private function maintenanceCases(User $panolero, Collection $teachers, $suppliers, $products, $locations): void
    {
        $service = app(MaintenanceRecordService::class);
        $unit = fn (string $key) => EquipmentUnit::where('product_id', $products[$key]->id)
            ->where('status', EquipmentUnit::STATUS_AVAILABLE)->orderByDesc('id')->firstOrFail();
        $open = fn (string $key, array $data) => $service->start($unit($key), $data + ['execution_mode' => MaintenanceRecord::MODE_OWN], $panolero);
        $checklist = ['rev_a_approved' => true, 'rev_b_approved' => true, 'pfg_approved' => true];

        $open('router', ['maintenance_type' => MaintenanceRecord::TYPE_PREVENTIVE, 'technical_notes' => 'Actualización de IOS XE y limpieza de ventiladores.']);
        $calibration = $open('analizador', [
            'maintenance_type' => MaintenanceRecord::TYPE_CALIBRATION, 'execution_mode' => MaintenanceRecord::MODE_EXTERNAL,
            'external_supplier_id' => $suppliers['microtec']->id, 'technical_notes' => 'Enviado a calibrar con certificado trazable.',
        ]);

        // Ligada a un informe abierto: el informe pasa a «en reparación».
        $apUnit = $unit('ap');
        $report = $this->formReport($teachers->firstWhere('email', 'docente4@sgia.cl'), [
            'subject' => 'Redes Inalámbricas', 'location_id' => $locations['ALNET']->id,
            'product_id' => $products['ap']->id, 'equipment_unit_id' => $apUnit->id,
            'problems' => [['type' => IncidentReport::PROBLEM_EQUIPMENT_FAILURE, 'description' => 'El access point se reinicia cada 20 minutos.']],
        ]);
        $service->start($apUnit, [
            'maintenance_type' => MaintenanceRecord::TYPE_CORRECTIVE, 'execution_mode' => MaintenanceRecord::MODE_OWN,
            'incident_report_id' => $report->id, 'technical_notes' => 'Se revisa el inyector PoE y el firmware.',
        ], $panolero);

        // Finalizada operativa, externa, con todo el checklist, repuestos, costo y OC del proveedor.
        $full = $open('notebook', [
            'maintenance_type' => MaintenanceRecord::TYPE_CORRECTIVE, 'execution_mode' => MaintenanceRecord::MODE_EXTERNAL,
            'external_supplier_id' => $suppliers['compintegral']->id, 'technical_notes' => 'Batería sin carga y bisagra suelta.',
        ]);
        $service->update($full, $checklist + [
            'rev_c_approved' => true, 'requires_additional_maintenance' => true, 'applies_recf' => true, 'repair_cost' => 85000,
            'spare_parts_used' => 'Batería original HP 45 Wh y bisagra derecha', 'purchase_order_number' => '4500000987',
        ], $panolero);
        $service->finish($full, MaintenanceRecord::RESULT_OPERATIONAL, null, $panolero, 'Cambio de batería y bisagra; prueba de 24 horas sin fallas.', now()->subDays(10));

        // Finalizada operativa con medios propios, sin REV-C (no aplica) y sin costo.
        $simple = $open('proyector_portatil', ['maintenance_type' => MaintenanceRecord::TYPE_PREVENTIVE]);
        $service->update($simple, $checklist + ['rev_c_approved' => null], $panolero);
        $service->finish($simple, MaintenanceRecord::RESULT_OPERATIONAL, 'Filtro limpio; brillo normal.', $panolero, 'Limpieza de filtro y lente.', now()->subDays(20));

        // Finalizada en baja: la unidad queda dada de baja.
        $dead = $open('raspberry', ['maintenance_type' => MaintenanceRecord::TYPE_CORRECTIVE, 'technical_notes' => 'Cortocircuito en la alimentación.']);
        $service->finish($dead, MaintenanceRecord::RESULT_WRITE_OFF, 'No tiene reparación: se da de baja.', $panolero, null, now()->subDays(15));

        // Anulada: la unidad vuelve a su estado.
        $service->cancel($open('switch', ['maintenance_type' => MaintenanceRecord::TYPE_PREVENTIVE]), 'Se abrió por error: la revisión era de otro switch.', $panolero);

        // Fichas en papel (mantenciones ya hechas): propia y externa con OC y costo.
        $paperUnit = EquipmentUnit::where('product_id', $products['fusionadora']->id)->orderBy('id')->firstOrFail();
        $service->recordHistorical(EquipmentUnit::where('product_id', $products['ups']->id)->orderBy('id')->firstOrFail(), [
            'performed_at' => now()->subMonths(5)->toDateString(), 'maintenance_type' => MaintenanceRecord::TYPE_PREVENTIVE,
            'execution_mode' => MaintenanceRecord::MODE_OWN, 'activity_description' => 'Prueba de autonomía y limpieza de bornes.',
        ], $panolero);
        $paper = $service->recordHistorical($paperUnit, [
            'performed_at' => now()->subYear()->toDateString(), 'maintenance_type' => MaintenanceRecord::TYPE_CALIBRATION,
            'execution_mode' => MaintenanceRecord::MODE_EXTERNAL, 'external_supplier_id' => $suppliers['microtec']->id,
            'activity_description' => 'Calibración anual del arco y alineamiento de núcleo.', 'purchase_order_number' => '4500000412', 'repair_cost' => 165000,
            'technical_notes' => 'Certificado N° CAL-2025-118.',
        ], $panolero);

        // Documentos: uno de cada tipo, con vigencia vencida, vigente o sin vigencia.
        $document = function (EquipmentUnit|int $unit, string $type, string $title, ?string $validUntil, ?MaintenanceRecord $record = null) use ($panolero): void {
            $unitId = $unit instanceof EquipmentUnit ? $unit->id : $unit;
            $content = $this->demoPdf($title, 'Documento de demostración de SGIA.');
            $path = MaintenanceDocument::DIRECTORY.'/demo-'.Str::uuid().'.pdf';
            Storage::disk('local')->put($path, $content);
            MaintenanceDocument::create([
                'equipment_unit_id' => $unitId, 'maintenance_record_id' => $record?->id, 'uploaded_by' => $panolero->id,
                'document_type' => $type, 'title' => $title, 'file_path' => $path, 'original_name' => Str::slug($title).'.pdf',
                'size_bytes' => strlen($content), 'valid_until' => $validUntil,
            ]);
        };
        $document($paperUnit, MaintenanceDocument::TYPE_CALIBRATION_CERTIFICATE, 'Certificado de calibración 2025', now()->subMonth()->toDateString(), $paper);
        $document($calibration->equipment_unit_id, MaintenanceDocument::TYPE_CALIBRATION_CERTIFICATE, 'Certificado de calibración vigente', now()->addMonths(11)->toDateString(), $calibration);
        $document($full->equipment_unit_id, MaintenanceDocument::TYPE_TECHNICAL_REPORT, 'Informe técnico de reparación', null, $full);
        $document(EquipmentUnit::where('product_id', $products['proyector_portatil']->id)->orderBy('id')->firstOrFail(), MaintenanceDocument::TYPE_MANUAL, 'Manual de usuario ViewSonic PA503S', null);
        $document(EquipmentUnit::where('product_id', $products['tablet']->id)->orderBy('id')->firstOrFail(), MaintenanceDocument::TYPE_WARRANTY, 'Garantía del fabricante (2 años)', now()->addYear()->toDateString());
        $document(EquipmentUnit::where('product_id', $products['router']->id)->orderBy('id')->firstOrFail(), MaintenanceDocument::TYPE_OTHER, 'Respaldo de configuración inicial', null);
    }

    /** Inventario: equipo retirado con sus unidades dadas de baja, fotos, código maestro y categoría de Oracle. */
    private function inventoryCases($products): void
    {
        $retired = $products['proyector_viejo'];
        EquipmentUnit::where('product_id', $retired->id)->update(['status' => EquipmentUnit::STATUS_WRITTEN_OFF, 'next_maintenance_at' => null]);
        $this->units->syncProductCounters($retired);

        foreach (['notebook' => [214, 226, 240], 'impresora3d' => [250, 236, 214], 'utp' => [222, 240, 226], 'maq_lan' => [230, 236, 250]] as $key => $rgb) {
            $path = "products/photos/demo-{$key}.png";
            Storage::disk('local')->put($path, $this->png($products[$key]->name, $rgb, 480, 360));
            $products[$key]->forceFill(['photo_path' => $path, 'updated_by' => $this->admin])->saveQuietly();
        }

        // Código maestro (`Art`) del maestro de artículos de Oracle en lo comprado con más frecuencia.
        foreach (['notebook' => 'OF33075', 'pc_dell' => 'OF33102', 'imac' => 'OF33240', 'switch' => 'OF41820', 'router' => 'OF41811',
            'osciloscopio' => 'OF52014', 'plc' => 'OF52230', 'utp' => 'OF61005', 'rj45' => 'OF61006', 'contactores' => 'OF63110'] as $key => $code) {
            $products[$key]->forceFill(['master_code' => $code])->saveQuietly();
        }
        if ($oracle = OracleCategory::query()->orderBy('id')->first()) {
            Product::whereKey([$products['notebook']->id, $products['tablet']->id, $products['nas']->id, $products['imac']->id])->update(['oracle_category_id' => $oracle->id]);
        }
    }

    /**
     * Unidades cargadas sin cajón (carga masiva, `docs/carga-masiva-inventario.md`): dos switches recién llegados
     * en el cajón «SIN-CAJON» del laboratorio de redes, por reubicar.
     */
    private function looseUnits(Collection $locations): void
    {
        $this->addUnits('switch', 2, $this->units->looseCajon($locations['ALNET']->id, $this->admin));
    }

    /**
     * Facturas en cada estado fuera del flujo principal: borrador subido sin confirmar (OC en camino), directa sin OC,
     * anulada con su razón e histórica (compra anterior, sin descuento ni stock).
     */
    private function invoiceCases(User $director, $products, $budgets, $careers): void
    {
        $intakes = app(InvoiceIntakeService::class);
        $line = fn (string $key, int $qty) => ['product_id' => $products[$key]->id, 'quantity' => $qty, 'unit_price' => (float) $products[$key]->reference_price];
        $draft = function (string $number, string $key, int $qty, array $attributes, int $daysAgo) use ($director, $products): InvoiceIntake {
            $intake = InvoiceIntake::create($attributes + [
                'user_id' => $director->id, 'pdf_path' => $this->storeInvoiceFile("factura-{$number}.pdf", $number),
                'document_number' => $number, 'status' => InvoiceIntake::STATUS_DRAFT,
                'raw_ocr_payload' => [
                    'invoice_number' => $number, 'supplier_id' => $products[$key]->supplier_id, 'ocr_available' => true,
                    'items' => [['name' => mb_strtoupper($products[$key]->name), 'quantity' => $qty, 'unit_price' => (float) $products[$key]->reference_price, 'area' => null]],
                ],
            ]);
            $at = now()->subDays($daysAgo);
            $intake->forceFill(['created_at' => $at, 'updated_at' => $at])->saveQuietly();

            return $intake;
        };

        // Borrador: la factura de la OC en camino (Zenner) ya subida y leída, sin confirmar.
        $inTransit = Purchase::where('status', Purchase::STATUS_IN_TRANSIT)->orderBy('id')->firstOrFail();
        $draft('9137', 'tarjeta', 1, ['annual_budget_id' => $inTransit->annual_budget_id, 'purchase_id' => $inTransit->id], 1);

        // Directa (sin orden de compra).
        $direct = $draft('4471', 'hdmi', 6, ['annual_budget_id' => $budgets['II']->id, 'without_purchase' => true], 12);
        $intakes->confirm($direct, '4471', [$line('hdmi', 6)], $director->id, withoutPurchase: true);

        // Anulada con su razón: revierte stock y presupuesto.
        $voided = $draft('4480', 'pendrive', 10, ['annual_budget_id' => $budgets['IC']->id, 'without_purchase' => true], 18);
        $intakes->confirm($voided, '4480', [$line('pendrive', 10)], $director->id, withoutPurchase: true);
        $intakes->cancel($voided->refresh(), $director->id, 'El proveedor emitió una nota de crédito: la reemplaza la factura 4495.');

        // Histórica: compra de un año anterior, registrada sin descontar presupuesto ni sumar stock.
        $history = $draft('3120', 'switch', 2, ['annual_budget_id' => null], 40);
        $intakes->confirmHistorical($history, '3120', [$line('switch', 2)], $director->id, 'Compra de 2025 registrada para completar el historial del laboratorio de Networking.', $careers['ISD']);
    }

    /**
     * Defensa: 4 insumos del pañol de Informática bajo el stock mínimo (con su alerta) para recorrer el flujo de compras
     * completo de `SGIA/defensa/GUION.md`. Repetible: cada vez deja el stock bajo otra vez.
     */
    private function defensa(): void
    {
        $admin = User::where('email', 'admin@sgia.cl')->value('id');
        $location = Location::where('code', 'PINF')->firstOrFail();
        $cajon = Cajon::firstOrCreate(['location_id' => $location->id, 'codigo' => 'INS-ELECTRONICA'], ['descripcion' => 'INS-ELECTRONICA en '.$location->nombre]);
        $career = Career::where('code', 'AP')->firstOrFail();
        $supplier = Supplier::where('name', self::SUPPLIERS['systelec'][0])->firstOrFail();
        $category = Category::firstOrCreate(['name' => 'Electrónica']);
        $alerts = app(StockAlertService::class);

        foreach (self::DEFENSA as $name => [$stock, $minimum, , $price]) {
            $product = Product::firstOrNew(['name' => $name]);
            if (! $product->exists) {
                $product->fill([
                    'barcode' => $this->codes->forType(Product::TYPE_SUPPLY, $career->id),
                    'description' => $name, 'type' => Product::TYPE_SUPPLY,
                    'supplier_id' => $supplier->id, 'cajon_id' => $cajon->id, 'location_id' => $location->id,
                    'area' => 'Electrónica', 'category_id' => $category->id, 'career_id' => $career->id,
                    'maintenance_priority' => 'C', 'created_by' => $admin,
                ]);
            }
            $product->fill([
                'quantity' => $stock, 'stock_minimo' => $minimum, 'reference_price' => $price,
                'is_active' => true, 'updated_by' => $admin,
            ])->save();

            $alerts->checkStock($product->fresh());
        }

        $this->command?->info('Defensa: 4 insumos bajo el stock mínimo ('.implode(', ', array_keys(self::DEFENSA)).').');
    }

    /**
     * Plano de una ubicación (REQ-22, `docs/mapa-salas.md`): medidas, zonas A/B/C, siete estantes y todos sus cajones
     * asignados. Repetible y sin pisar lo que ya existe.
     */
    public function seedLocation(Location $location): void
    {
        DB::transaction(function () use ($location) {
            if (! $location->hasMapDimensions()) {
                [$width, $height] = self::DIMENSIONS[$location->tipo] ?? self::DIMENSIONS[Location::TIPO_SALA];
                $location->update(['map_width_cm' => $width, 'map_height_cm' => $height]);
            }

            $zonas = $this->seedZonas($location);
            $estantes = $this->seedEstantes($location, $zonas);
            $this->seedCajones($location, $estantes);
        });
    }

    /** @return array<string, Zona> */
    private function seedZonas(Location $location): array
    {
        $width = $location->mapWidth();
        $height = $location->mapHeight();
        $zonas = [];

        foreach (self::ZONAS as $nombre => [$x, $y, $w, $h]) {
            $zonas[$nombre] = Zona::firstOrCreate(
                ['location_id' => $location->id, 'nombre' => $nombre],
                ['x' => $this->round($width * $x), 'y' => $this->round($height * $y), 'width' => $this->round($width * $w), 'depth' => $this->round($height * $h)],
            );
        }

        return $zonas;
    }

    /**
     * Tres estantes verticales en la zona A y dos horizontales en B y en C, repartidos dentro de su zona.
     *
     * @param  array<string, Zona>  $zonas
     * @return list<Estante>
     */
    private function seedEstantes(Location $location, array $zonas): array
    {
        $a = $zonas['Zona A'];
        $b = $zonas['Zona B'];
        $c = $zonas['Zona C'];
        $vertical = $this->round(min(2000, $a->depth * 0.6));
        // Dos estantes horizontales por zona: cada uno ocupa el 38 % del ancho, con aire al costado y al medio.
        $horizontal = $this->round(min(2000, $b->width * 0.38));

        $planned = [];
        foreach ([1, 2, 3] as $i) {
            $planned[] = ['EST-A'.$i, $a, $vertical, 70, 90, $a->x + $a->width * $i / 4 - 35, $a->y + ($a->depth - $vertical) / 2];
        }
        foreach ([[$b, 'B', 0.15], [$c, 'C', 0.5]] as [$zona, $letra, $top]) {
            foreach ([1 => 0.08, 2 => 0.54] as $i => $left) {
                $planned[] = ["EST-{$letra}{$i}", $zona, $horizontal, 80, 0, $zona->x + $zona->width * $left, $zona->y + $zona->depth * $top];
            }
        }

        foreach ($planned as [$codigo, $zona, $width, $depth, $rotation, $x, $y]) {
            if (Estante::where('location_id', $location->id)->where('codigo', $codigo)->exists()) {
                continue;
            }

            $position = [$this->round($x), $this->round($y)];
            $rect = $this->map->occupiedRect($position[0], $position[1], $width, $depth, $rotation);
            $fits = $this->map->contains($this->map->roomRect($location), $rect)
                && $this->map->overlappingEstante($location->id, $rect) === null;

            if (! $fits) {
                $position = $this->map->placeEstante($location, $width, $depth, $rotation, $zona);
                if ($position === null) {
                    continue;
                }
            }

            Estante::create([
                'location_id' => $location->id, 'zona_id' => $zona->id, 'codigo' => $codigo,
                'x' => $position[0], 'y' => $position[1], 'width' => $width, 'depth' => $depth, 'rotation' => $rotation,
            ]);
        }

        return Estante::where('location_id', $location->id)->orderBy('codigo')->get()->all();
    }

    /**
     * Sin cajones, crea dos por estante; los cajones sueltos se reparten en orden entre los estantes de la sala.
     *
     * @param  list<Estante>  $estantes
     */
    private function seedCajones(Location $location, array $estantes): void
    {
        if ($estantes === []) {
            return;
        }

        if (! $location->cajones()->exists()) {
            foreach ($estantes as $estante) {
                $sufijo = substr($estante->codigo, strrpos($estante->codigo, '-') + 1);
                foreach (range(1, self::CAJONES_POR_ESTANTE) as $n) {
                    Cajon::create([
                        'location_id' => $location->id, 'estante_id' => $estante->id,
                        'codigo' => "{$sufijo}-{$n}", 'descripcion' => "Cajón {$n} del estante {$estante->codigo}",
                    ]);
                }
            }

            return;
        }

        $sueltos = $location->cajones()->whereNull('estante_id')->orderBy('codigo')->get();
        foreach ($sueltos->values() as $i => $cajon) {
            $cajon->update(['estante_id' => $estantes[$i % count($estantes)]->id]);
        }
    }

    private function round(float $value): int
    {
        return (int) (round($value / RoomMapService::GRID_CM) * RoomMapService::GRID_CM);
    }

    /** Informe del formulario nuevo con firma (PNG en el disco privado), como lo deja IncidentReportService. */
    private function formReport(User $reporter, array $data): IncidentReport
    {
        $signature = 'incidents/signatures/demo-'.Str::uuid().'.png';
        Storage::disk('local')->put($signature, $this->png($data['teacher_name'] ?? $reporter->name, [255, 255, 255], 320, 120, true));
        $at = now()->subHours(mt_rand(1, 6));

        $report = IncidentReport::create($data + [
            'code' => IncidentReport::generateUniqueCode(), 'reported_by' => $reporter->id, 'teacher_name' => $reporter->name,
            'title' => 'Informe de novedades — '.$data['subject'], 'description' => collect($data['problems'])->pluck('description')->join(' '),
            'severity' => IncidentReport::SEVERITY_MEDIUM, 'request_type' => IncidentReport::REQUEST_FAILURE,
            'status' => IncidentReport::STATUS_REPORTED, 'report_date' => $at->toDateString(),
            'signature_path' => $signature, 'signed_at' => $at,
        ]);
        $report->forceFill(['created_at' => $at, 'updated_at' => $at])->saveQuietly();

        return $report;
    }

    /** Imagen PNG de demostración: un rótulo sobre un color, o un trazo de firma. */
    private function png(string $label, array $rgb, int $width, int $height, bool $signature = false): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefilledrectangle($image, 0, 0, $width, $height, (int) imagecolorallocate($image, ...$rgb));
        $ink = (int) imagecolorallocate($image, 40, 44, 90);
        if ($signature) {
            for ($x = 12; $x < $width - 16; $x += 3) {
                imageline($image, $x, (int) ($height / 2 + sin($x / 11) * 22), $x + 3, (int) ($height / 2 + sin(($x + 3) / 11) * 22), $ink);
            }
        }
        imagestring($image, 4, 12, $height - 24, mb_convert_encoding($label, 'ISO-8859-1', 'UTF-8'), $ink);
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    private function demoPdf(string $title, string $body): string
    {
        $dompdf = new Dompdf;
        $dompdf->loadHtml('<html><body style="font-family: DejaVu Sans, sans-serif; padding: 40px;"><h1 style="font-size: 20px;">'.e($title)
            .'</h1><p style="font-size: 13px; color: #555;">'.e($body).'</p></body></html>');
        $dompdf->render();

        return (string) $dompdf->output();
    }
}
