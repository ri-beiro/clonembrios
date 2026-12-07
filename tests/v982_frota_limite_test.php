<?php
require_once __DIR__.'/../api/services/FrotaSemanal.php';
foreach ([1,3,10,100] as $n) { if (FrotaSemanal::validarLimite(true,$n)!==$n) throw new RuntimeException('Limite divergente'); echo "PASS limite $n\n"; }
if (FrotaSemanal::validarLimite(false,100)!==100) throw new RuntimeException('Legado');
echo "PASS legado 100\n";
foreach ([[true,0],[true,101],[true,'10'],[true,10.5],[false,10]] as [$s,$n]) {
    try { FrotaSemanal::validarLimite($s,$n); } catch (InvalidArgumentException) { echo "PASS limite inválido recusado\n"; continue; }
    throw new RuntimeException('Limite deveria ser recusado');
}
