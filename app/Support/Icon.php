<?php

namespace App\Support;

/** Ikon Phosphor (MIT) dari resources/icons/phosphor.php. Hanya tampilan; tidak menyentuh logika aplikasi. */
class Icon
{
    /** @var array<string, array<string, string>>|null */
    private static ?array $data = null;

    public static function ph(string $name, string $weight = 'regular', string $class = ''): string
    {
        self::$data ??= require resource_path('icons/phosphor.php');
        $inner = self::$data[$name][$weight] ?? self::$data[$name]['regular'] ?? '';
        $class = trim('ph '.$class);

        return '<svg class="'.e($class).'" viewBox="0 0 256 256" fill="currentColor" aria-hidden="true" focusable="false">'.$inner.'</svg>';
    }
}
