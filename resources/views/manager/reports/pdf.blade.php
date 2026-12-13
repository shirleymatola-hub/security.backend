<!DOCTYPE html>
<html lang="pt">
<head>
    <meta charset="UTF-8">
    <title>Relatório Estatístico de Ocorrências Policiais - {{ $station->name ?? 'Subunidade' }}</title>
    <style>
        @page { margin: 18mm 14mm 16mm 14mm; }
        body { font-family: DejaVu Sans, Arial, sans-serif; font-size: 10px; color: #111827; margin: 0; line-height: 1.35; }
        .header { border-bottom: 2px solid #0f2f5f; padding-bottom: 10px; margin-bottom: 12px; }
        .header-table { width: 100%; border-collapse: collapse; }
        .header-table td { vertical-align: middle; }
        .logo { width: 62px; height: auto; }
        .title-block { text-align: center; }
        .title { margin: 0; font-size: 16px; font-weight: bold; color: #0f2f5f; text-transform: uppercase; letter-spacing: 0.2px; }
        .subtitle { margin: 4px 0 0; font-size: 9.5px; color: #334155; }
        .meta { margin-top: 10px; width: 100%; border-collapse: collapse; }
        .meta td { padding: 2px 4px 2px 0; font-size: 9.5px; vertical-align: top; }
        .meta .label { width: 23%; color: #334155; font-weight: bold; }
        .meta .value { width: 27%; color: #111827; }
        .section { margin-bottom: 10px; page-break-inside: avoid; }
        .section h3 { margin: 0 0 5px 0; font-size: 10.5px; color: #0f2f5f; border-bottom: 1px solid #cbd5e1; padding-bottom: 3px; }
        table.data { width: 100%; border-collapse: collapse; }
        table.data th { background: #0f2f5f; color: #ffffff; padding: 5px 6px; text-align: left; font-size: 8.8px; text-transform: uppercase; }
        table.data td { padding: 4px 6px; border-bottom: 1px solid #dbe3ee; font-size: 9.5px; color: #111827; }
        table.data tr:nth-child(even) td { background: #f8fafc; }
        .num { text-align: right; white-space: nowrap; }
        .total-row td { font-weight: bold; background: #eef4fb; border-top: 1px solid #94a3b8; }
        .summary { font-size: 9.5px; text-align: justify; margin: 0; padding: 7px 8px; background: #f8fafc; border: 1px solid #dbe3ee; color: #111827; }
        .footer { position: fixed; left: 0; right: 0; bottom: -10mm; font-size: 8px; color: #475569; border-top: 1px solid #cbd5e1; padding-top: 4px; }
        .footer-table { width: 100%; border-collapse: collapse; }
        .footer-table td { vertical-align: bottom; }
        .page-number:before { content: counter(page); }
    </style>
</head>
<body>
    @php
        $total = (int) ($report['total'] ?? 0);
        $pending = (int) ($report['pending'] ?? 0);
        $investigating = (int) ($report['investigating'] ?? 0);
        $resolved = (int) ($report['resolved'] ?? 0);
        $archived = (int) ($report['archived'] ?? 0);
        $resolutionRate = $report['resolution_rate'] ?? ($total > 0 ? round(($resolved / $total) * 100, 1) : 0);

        $periodo = ($isAllTime ?? false)
            ? 'Histórico (todas as ocorrências)'
            : trim(($report['month_name'] ?? '') . ' ' . ($year ?? ''));

        $emissao = now()->format('d/m/Y H:i');
        $responsavel = auth()->check() ? (auth()->user()->name ?? null) : null;

        $logoPath = public_path('images/smp-logo.png');
        $logoData = (is_file($logoPath) && is_readable($logoPath))
            ? ('data:image/png;base64,' . base64_encode(file_get_contents($logoPath)))
            : null;

        $pct = function ($count) use ($total) {
            $value = (int) $count;
            return $total > 0 ? round(($value / $total) * 100, 1) : 0;
        };

        $categoryRows = collect($report['by_category'] ?? []);
        $topCategory = $categoryRows->sortByDesc('count')->first();
        $topCategoryName = $topCategory['category'] ?? 'N/D';
        $topCategoryCount = (int) ($topCategory['count'] ?? 0);
        $topCategoryPct = $pct($topCategoryCount);

        $priorityRows = collect($report['by_priority'] ?? []);
        $topPriority = $priorityRows->sortByDesc('count')->first();
        $topPriorityName = $topPriority['label'] ?? 'N/D';
        $topPriorityCount = (int) ($topPriority['count'] ?? 0);
        $topPriorityPct = $pct($topPriorityCount);
    @endphp

    <div class="header">
        <table class="header-table">
            <tr>
                <td style="width: 15%; text-align: left;">
                    @if($logoData)
                        <img src="{{ $logoData }}" alt="SMP Matola" class="logo">
                    @endif
                </td>
                <td style="width: 70%;" class="title-block">
                    <p class="title">Relatório Estatístico de Ocorrências Policiais</p>
                    <p class="subtitle">Sistema de Monitoramento Policial (SMP) - Matola</p>
                </td>
                <td style="width: 15%;"></td>
            </tr>
        </table>

        <table class="meta">
            <tr>
                <td class="label">Subunidade policial:</td>
                <td class="value">{{ $station->name ?? 'N/D' }}</td>
                <td class="label">Código da subunidade:</td>
                <td class="value">{{ $station->code ?? 'N/D' }}</td>
            </tr>
            <tr>
                <td class="label">Período de referência:</td>
                <td class="value">{{ $periodo }}</td>
                <td class="label">Data de emissão:</td>
                <td class="value">{{ $emissao }}</td>
            </tr>
            <tr>
                <td class="label">Esquadra de tutela:</td>
                <td class="value">{{ optional($tutelage ?? null)->name ?? 'Não confirmada' }}</td>
                <td class="label">Código da esquadra:</td>
                <td class="value">{{ optional($tutelage ?? null)->code ?? '—' }}</td>
            </tr>
            @if($responsavel)
            <tr>
                <td class="label">Responsável pela emissão:</td>
                <td class="value" colspan="3">{{ $responsavel }}</td>
            </tr>
            @endif
        </table>
    </div>

    <div class="section">
        <h3>1. Resumo das ocorrências</h3>
        <table class="data">
            <thead>
                <tr>
                    <th>Indicador</th>
                    <th class="num">Valor</th>
                </tr>
            </thead>
            <tbody>
                <tr><td>Total de ocorrências</td><td class="num">{{ $total }}</td></tr>
                <tr><td>Pendentes</td><td class="num">{{ $pending }}</td></tr>
                <tr><td>Em acompanhamento</td><td class="num">{{ $investigating }}</td></tr>
                <tr><td>Concluídas</td><td class="num">{{ $resolved }}</td></tr>
                <tr><td>Arquivadas</td><td class="num">{{ $archived }}</td></tr>
                <tr class="total-row"><td>Taxa de resolução</td><td class="num">{{ $resolutionRate }}%</td></tr>
            </tbody>
        </table>
    </div>

    <div class="section">
        <h3>2. Distribuição das ocorrências por categoria</h3>
        <table class="data">
            <thead>
                <tr>
                    <th>Categoria</th>
                    <th class="num">Quantidade</th>
                    <th class="num">Percentagem</th>
                </tr>
            </thead>
            <tbody>
                @forelse($categoryRows as $item)
                    @php $count = (int) ($item['count'] ?? 0); @endphp
                    <tr>
                        <td>{{ $item['category'] ?? 'N/D' }}</td>
                        <td class="num">{{ $count }}</td>
                        <td class="num">{{ $pct($count) }}%</td>
                    </tr>
                @empty
                    <tr><td colspan="3">Sem dados para o período seleccionado.</td></tr>
                @endforelse
                <tr class="total-row">
                    <td>Total</td>
                    <td class="num">{{ $total }}</td>
                    <td class="num">{{ $total > 0 ? '100%' : '0%' }}</td>
                </tr>
            </tbody>
        </table>
    </div>

    <div class="section">
        <h3>3. Distribuição das ocorrências por prioridade</h3>
        <table class="data">
            <thead>
                <tr>
                    <th>Prioridade</th>
                    <th class="num">Quantidade</th>
                    <th class="num">Percentagem</th>
                </tr>
            </thead>
            <tbody>
                @forelse($priorityRows as $item)
                    @php $count = (int) ($item['count'] ?? 0); @endphp
                    <tr>
                        <td>{{ $item['label'] ?? 'N/D' }}</td>
                        <td class="num">{{ $count }}</td>
                        <td class="num">{{ $pct($count) }}%</td>
                    </tr>
                @empty
                    <tr><td colspan="3">Sem dados para o período seleccionado.</td></tr>
                @endforelse
                <tr class="total-row">
                    <td>Total</td>
                    <td class="num">{{ $total }}</td>
                    <td class="num">{{ $total > 0 ? '100%' : '0%' }}</td>
                </tr>
            </tbody>
        </table>
    </div>

    <div class="section">
        <h3>4. Síntese dos resultados</h3>
        <p class="summary">
            No período de referência {{ $periodo }}, a subunidade {{ $station->name ?? 'N/D' }} registou {{ $total }} ocorrência(s),
            das quais {{ $resolved }} concluída(s), {{ $investigating }} em acompanhamento, {{ $archived }} arquivada(s) e {{ $pending }} pendente(s),
            correspondendo a uma taxa de resolução de {{ $resolutionRate }}%.
            @if($total > 0)
                A categoria com maior incidência foi {{ $topCategoryName }} ({{ $topCategoryCount }}; {{ $topCategoryPct }}%),
                e a prioridade mais frequente foi {{ $topPriorityName }} ({{ $topPriorityCount }}; {{ $topPriorityPct }}%).
            @else
                Não foram registadas ocorrências no período seleccionado.
            @endif
        </p>
    </div>

    <div class="footer">
        <table class="footer-table">
            <tr>
                <td>SMP - Sistema de Monitoramento Policial | Matola</td>
                <td style="text-align: right;">Página <span class="page-number"></span></td>
            </tr>
        </table>
    </div>
</body>
</html>
