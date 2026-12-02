<?php
$p='D:\security\security.backend-atualizado\app\Services\MapService.php';
$s=file_get_contents($p);
$s=str_replace('$operationalOnly = (bool) ($options[\'operational_only\'] ?? true);','$operationalOnly = (bool) ($options[\'operational_only\'] ?? false);',$s);
file_put_contents($p,$s); echo "ok";
