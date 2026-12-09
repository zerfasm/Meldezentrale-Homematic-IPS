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

/**
 * Sortierbare Tabellen: Klick auf einen Spaltenkopf sortiert auf-/absteigend.
 * Tabellen brauchen class="mzsort" und data-key (eindeutig). Zellen koennen data-s fuer den Sortierwert haben.
 * Die gewaehlte Sortierung bleibt im Browser gespeichert und wird nach jeder Aktualisierung wieder angewendet.
 */
if (!function_exists('Meldezentrale_SortScript')) {
    function Meldezentrale_SortScript(): string
    {
        return '<script>(function(){'
            . 'function val(c){if(!c)return "";var s=c.getAttribute("data-s");if(s!==null&&s!==""&&!isNaN(s))return parseFloat(s);if(s!==null)return s.toLowerCase();var t=c.textContent.trim();'
            . 'var d=t.match(/^(\\d{2})\\.(\\d{2})\\.(\\d{4})(?:\\s+(\\d{2}):(\\d{2})(?::(\\d{2}))?)?/);if(d)return new Date(+d[3],d[2]-1,+d[1],+(d[4]||0),+(d[5]||0),+(d[6]||0)).getTime();'
            . 'var n=t.match(/^[+-]?\\d+(?:,\\d+)?/);if(n&&/^[+-]?\\d+(,\\d+)?(\\s|$|V|%)/.test(t))return parseFloat(n[0].replace(",","."));return t.toLowerCase();}'
            . 'function sortT(tb,col,dir){var rows=Array.prototype.slice.call(tb.rows,1);rows.sort(function(a,b){var x=val(a.cells[col]),y=val(b.cells[col]);'
            . 'if(typeof x==="number"&&typeof y==="number")return (x-y)*dir;if(x==="")return 1;if(y==="")return -1;return String(x).localeCompare(String(y),"de")*dir;});'
            . 'var body=tb.rows[1]?tb.rows[1].parentNode:tb;rows.forEach(function(r){body.appendChild(r);});'
            . 'var hs=tb.rows[0].cells;for(var i=0;i<hs.length;i++){hs[i].textContent=hs[i].textContent.replace(/ [▲▼]$/,"");}if(hs[col])hs[col].textContent+=(dir>0?" ▲":" ▼");}'
            . 'window.mzSortInit=function(){var ts=document.querySelectorAll("table.mzsort");for(var t=0;t<ts.length;t++){(function(tb){if(tb.dataset.init)return;tb.dataset.init=1;var key="mzsort:"+tb.dataset.key;'
            . 'var hs=tb.rows[0]?tb.rows[0].cells:[];for(var i=0;i<hs.length;i++){(function(i){if(!hs[i].textContent.trim())return;hs[i].style.cursor="pointer";hs[i].title="Klicken zum Sortieren";'
            . 'hs[i].onclick=function(){var cur={};try{cur=JSON.parse(localStorage.getItem(key)||"{}");}catch(e){}var dir=(cur.c===i)?-cur.d:1;'
            . 'try{localStorage.setItem(key,JSON.stringify({c:i,d:dir}));}catch(e){}sortT(tb,i,dir);};})(i);}'
            . 'try{var s=JSON.parse(localStorage.getItem(key)||"null");if(s&&s.c!==undefined)sortT(tb,s.c,s.d);}catch(e){}})(ts[t]);}};mzSortInit();'
            . '})();</script>';
    }
}

/** HTML-Variable im Ordner anlegen bzw. finden */
if (!function_exists('Meldezentrale_ListVariable')) {
    function Meldezentrale_ListVariable(int $cat, string $ident, string $name, int $pos): int
    {
        $vid = @IPS_GetObjectIDByIdent($ident, $cat);
        if (!$vid) {
            $vid = IPS_CreateVariable(3);
            IPS_SetParent($vid, $cat);
            IPS_SetIdent($vid, $ident);
            IPS_SetName($vid, $name);
            IPS_SetVariableCustomProfile($vid, '~HTMLBox');
            IPS_SetPosition($vid, $pos);
        }
        return $vid;
    }
}
