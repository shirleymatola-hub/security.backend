<?php
$p='D:\security\security.backend-atualizado\app\Services\SuperAdmin\OperationalDataService.php';
$s=file_get_contents($p);
$old=<<<'OLD'
    /** Todos os postos policiais (ativos e inativos), ordenados por id. */
    public function stations(): array
    {
        return PoliceStation::query()
            ->select('id', 'name', 'code', 'address', 'phone', 'email', 'latitude', 'longitude', 'district_id', 'commander_id', 'is_active')
            ->with(['district:id,name', 'commander:id,name'])
            ->withCount(['officers', 'incidents'])
            ->orderBy('id')
            ->get()
OLD;
$new=<<<'NEW'
    /** Todos os postos policiais (ativos e inativos), ordenados por id. */
    public function stations(bool $onlyWithinAreaDeEstudo = false): array
    {
        $q = PoliceStation::query()
            ->select('id', 'name', 'code', 'address', 'phone', 'email', 'latitude', 'longitude', 'district_id', 'commander_id', 'is_active', 'tipo_posto', 'bairro')
            ->with(['district:id,name', 'commander:id,name'])
            ->withCount(['officers', 'incidents'])
            ->orderBy('id');
        if ($onlyWithinAreaDeEstudo) { $q->withinAreaDeEstudo(); }
        return $q->get()
NEW;
if(strpos($s,$old)!==false){ $s=str_replace($old,$new,$s); }
$s=str_replace(
"                'is_active' => (bool) \$s->is_active,",
"                'tipo_posto' => \$s->tipo_posto,\n                'bairro' => \$s->bairro,\n                'is_active' => (bool) \$s->is_active,",
$s
);
file_put_contents($p,$s); echo "ok";
