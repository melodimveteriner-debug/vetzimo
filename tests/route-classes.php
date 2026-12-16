<?php
declare(strict_types=1);
// Rota ve görev dosyalarında ad alanı yazılmadan çağrılan sınıf kalmasın: "new X(" ya da "X::" biçiminde
// kullanılan her kısa sınıf adı ya "use" ile içe aktarılmış ya da PHP'nin kendi sınıfı olmalı.
// (Ör. "new Commerce($db)" içe aktarılmadan yazılırsa sayfa 500 hatası verir; sözdizimi denetimi bunu yakalamaz.)
$root=dirname(__DIR__); $bad=[];
foreach (array_merge([$root.'/public/index.php'],glob($root.'/bin/*.php')) as $f) {
    $t=array_values(array_filter(token_get_all((string)file_get_contents($f)),fn($x)=>!is_array($x) || !in_array($x[0],[T_WHITESPACE,T_COMMENT,T_DOC_COMMENT],true)));
    $imported=[]; $ns=false; $depth=0;
    foreach ($t as $i=>$x) {
        if ($x==='{') $depth++; elseif ($x==='}') $depth--;
        if (is_array($x) && $x[0]===T_NAMESPACE) $ns=true;
        if (is_array($x) && $x[0]===T_USE && $depth===0) {           // use A\B; use A\B as C; use A\{B,C};
            $j=$i+1; $prefix='';
            while (isset($t[$j]) && $t[$j]!==';') {
                $y=$t[$j];
                if (is_array($y) && in_array($y[0],[T_NAME_QUALIFIED,T_STRING,T_NAME_FULLY_QUALIFIED],true)) {
                    $alias=(isset($t[$j+1][0]) && $t[$j+1][0]===T_AS) ? $t[$j+2][1] : substr(strrchr('\\'.$y[1],'\\'),1);
                    if (!(isset($t[$j+1]) && $t[$j+1]===T_NS_SEPARATOR)) $imported[$alias]=true;
                    if (isset($t[$j+1][0]) && $t[$j+1][0]===T_AS) $j+=2;
                }
                $j++;
            }
        }
    }
    if ($ns) continue;
    foreach ($t as $i=>$x) {
        $n=null;
        if (is_array($x) && $x[0]===T_NEW && is_array($t[$i+1] ?? null) && $t[$i+1][0]===T_STRING) $n=$t[$i+1][1];
        if (is_array($x) && $x[0]===T_STRING && is_array($t[$i+1] ?? null) && $t[$i+1][0]===T_DOUBLE_COLON
            && !(is_array($t[$i-1] ?? null) && in_array($t[$i-1][0],[T_OBJECT_OPERATOR,T_NULLSAFE_OBJECT_OPERATOR,T_DOUBLE_COLON],true))) $n=$x[1];
        if ($n===null || isset($imported[$n]) || in_array(strtolower($n),['self','static','parent'],true)) continue;
        if (class_exists($n,false) || interface_exists($n,false) || enum_exists($n,false)) continue;
        $bad[basename($f).':'.$x[2].' '.$n]=true;
    }
}
if ($bad) { fwrite(STDERR,"İçe aktarılmamış sınıf:\n  ".implode("\n  ",array_keys($bad))."\n"); exit(1); }
echo "rota sınıfları: tamam\n";
