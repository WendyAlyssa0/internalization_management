<?php
/**
 * Branding helpers shared by the public website and the sign-up page.
 */

if (!function_exists('psu_lion')) {
    /**
     * The PSU lion mascot (styles: asset/css/public/psu_lion.css).
     * A realistic artwork placed at asset/img/psu-lion-hero.png (transparent PNG)
     * is used when present; otherwise the golden, black-striped silhouette.
     */
    function psu_lion(string $extraClass = '', string $assetPrefix = '../'): string {
        $class = trim('psu-lion ' . $extraClass);
        if (is_file(__DIR__ . '/../asset/img/psu-lion-hero.png')) {
            return '<div class="' . htmlspecialchars($class, ENT_QUOTES, 'UTF-8') . ' psu-lion--photo" aria-hidden="true">'
                 . '<img src="' . htmlspecialchars($assetPrefix, ENT_QUOTES, 'UTF-8') . 'asset/img/psu-lion-hero.png" alt=""></div>';
        }
        return '<div class="' . htmlspecialchars($class, ENT_QUOTES, 'UTF-8') . '" aria-hidden="true"><div class="psu-lion-body"></div></div>';
    }
}
