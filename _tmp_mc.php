<?php
$p='D:\security\security.backend-atualizado\app\Http\Controllers\Api\MapController.php';
$s=file_get_contents($p);
$s=str_replace(
"        \$withinAreaDeEstudo = \$request->boolean('area_de_estudo', true);\n        \$geoJson = \$this->mapService->getStationsGeoJson(null, \$mainOnly, \$withinAreaDeEstudo, [\n            'include_postos' => \$request->boolean('include_postos', false),\n            'include_sernic' => \$request->boolean('include_sernic', false),\n            'operational_only' => \$request->boolean('operational_only', true),\n            'cartographic' => \$request->boolean('cartographic', true),\n        ]);",
"        \$withinAreaDeEstudo = \$request->boolean('area_de_estudo', false);\n        \$geoJson = \$this->mapService->getStationsGeoJson(null, \$mainOnly, \$withinAreaDeEstudo, [\n            'include_postos' => \$request->boolean('include_postos', false),\n            'include_sernic' => \$request->boolean('include_sernic', false),\n            'operational_only' => \$request->boolean('operational_only', \$withinAreaDeEstudo),\n            'cartographic' => \$request->boolean('cartographic', false),\n        ]);",
$s
);
$s=str_replace("\$withinAreaDeEstudo = \$request->boolean('area_de_estudo', true);", "\$withinAreaDeEstudo = \$request->boolean('area_de_estudo', false);", $s);
file_put_contents($p,$s); echo "ok";
