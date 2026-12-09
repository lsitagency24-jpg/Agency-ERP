<?php

namespace App\Support;

/** Identifies the deployed build so open browser tabs can notice a new release and refresh themselves. */
class BuildId
{
    public static function get(): string
    {
        static $id = null;
        if ($id !== null) {
            return $id;
        }
        $file = base_path('DEPLOY_VERSION');
        if (is_file($file) && ($v = trim((string) file_get_contents($file))) !== '') {
            return $id = $v;
        }
        $manifest = public_path('build/manifest.json');

        return $id = is_file($manifest) ? 'm'.filemtime($manifest) : 'dev';
    }
}
