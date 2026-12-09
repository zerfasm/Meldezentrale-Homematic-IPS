<?php

declare(strict_types=1);

/** Gemeinsame Suche nach dem Ordner "Servicemeldungen" fuer alle Instanzen der Meldezentrale */
if (!function_exists('Meldezentrale_FindServiceCategory')) {
    function Meldezentrale_FindServiceCategory(int $configured): int
    {
        // 1. in der Instanz ausgewaehlter Ordner
        if ($configured > 0 && IPS_CategoryExists($configured)) {
            return $configured;
        }
        // 2. irgendein Ordner namens "Servicemeldungen" (egal wo im Objektbaum)
        foreach (IPS_GetCategoryList() as $cid) {
            if (IPS_GetName($cid) == 'Servicemeldungen') {
                return $cid;
            }
        }
        // 3. neu anlegen
        $cat = IPS_CreateCategory();
        IPS_SetName($cat, 'Servicemeldungen');
        IPS_SetParent($cat, 0);
        return $cat;
    }
}
