<?php

namespace Database\Seeders;

use App\Models\Career;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

class CareerSeeder extends Seeder
{
    /**
     * Carreras de las tres áreas de la sede (inacap.cl, dic 2026). El nivel de las nuevas es aproximado.
     *
     * @var array<string, array{0: string, 1: string, 2: string}> code => [name, level, area]
     */
    public const CAREERS = [
        'AP' => ['Analista Programador', Career::LEVEL_TECHNICIAN, Career::AREA_INFORMATICA],
        'IC' => ['Ingeniería en Ciberseguridad', Career::LEVEL_PROFESSIONAL, Career::AREA_INFORMATICA],
        'IIA' => ['Ingeniería en IA Aplicada a la Transformación Empresarial', Career::LEVEL_PROFESSIONAL, Career::AREA_INFORMATICA],
        'II' => ['Ingeniería en Informática', Career::LEVEL_PROFESSIONAL, Career::AREA_INFORMATICA],
        'ISD' => ['Ingeniería en Telecomunicaciones y Servicios Digitales', Career::LEVEL_PROFESSIONAL, Career::AREA_INFORMATICA],
        'TSD' => ['Técnico en Telecomunicaciones y Servicios Digitales', Career::LEVEL_TECHNICIAN, Career::AREA_INFORMATICA],
        'ADV' => ['Animación Digital y Videojuegos', Career::LEVEL_TECHNICIAN, Career::AREA_DISENO],
        'DMP' => ['Diseño de Moda Profesional', Career::LEVEL_PROFESSIONAL, Career::AREA_DISENO],
        'DDP' => ['Diseño Digital Profesional', Career::LEVEL_PROFESSIONAL, Career::AREA_DISENO],
        'DDW' => ['Diseño Digital y Web', Career::LEVEL_TECHNICIAN, Career::AREA_DISENO],
        'PMT' => ['Producción de Moda y Tecnología', Career::LEVEL_TECHNICIAN, Career::AREA_DISENO],
        'VDI' => ['Videojuegos y Diseño Inmersivo', Career::LEVEL_PROFESSIONAL, Career::AREA_DISENO],
        'ELE' => ['Electrónica', Career::LEVEL_TECHNICIAN, Career::AREA_AUTOMATIZACION],
        'IAR' => ['Ingeniería en Automatización y Robótica', Career::LEVEL_PROFESSIONAL, Career::AREA_AUTOMATIZACION],
        'IES' => ['Ingeniería en Electrónica y Sistemas Inteligentes', Career::LEVEL_PROFESSIONAL, Career::AREA_AUTOMATIZACION],
        'TAR' => ['Técnico en Automatización y Robótica', Career::LEVEL_TECHNICIAN, Career::AREA_AUTOMATIZACION],
    ];

    public function run(): void
    {
        $existing = Career::all();

        foreach (self::CAREERS as $code => [$name, $level, $area]) {
            $career = Career::where('code', $code)->first()
                ?? $existing->first(fn (Career $c) => $this->normalize($c->name) === $this->normalize($name));

            if ($career) {
                // Las existentes conservan su nombre (los usuarios la nombran en `users.area`); solo se completa lo que falta.
                $career->update(['code' => $code, 'area' => $career->area ?? $area]);
            } else {
                Career::create(['name' => $name, 'level' => $level, 'code' => $code, 'area' => $area]);
            }
        }
    }

    private function normalize(string $value): string
    {
        return Str::lower(Str::ascii($value));
    }
}
