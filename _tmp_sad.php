<?php
$p='D:\security\security.backend-atualizado\app\Http\Controllers\SuperAdmin\DashboardController.php';
if(!file_exists($p)){echo "nf";exit;}
$s=file_get_contents($p);
if(strpos($s,'withinAreaDeEstudo')===false){
  $s=str_replace('PoliceStation::where(\'is_active\', true)->count()', 'PoliceStation::where(\'is_active\', true)->withinAreaDeEstudo()->count()', $s);
  file_put_contents($p,$s);
}
echo "ok";
