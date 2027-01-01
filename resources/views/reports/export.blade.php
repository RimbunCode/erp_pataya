<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>{{ $title }}</title>
    <style>
        /* Margin atas mulai halaman kedua memuat judul tabel yang digambar `ReportExporter::drawPdfHeader`. */
        @page { margin: {{ 34 + $layout['headerHeight'] }}pt 34pt 34pt 34pt; }
        @page :first { margin-top: 34pt; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 9px; color: #111; }
        h1 { font-size: 14px; margin: 3pt 0 4px 0; }
        p { margin: 2px 0; }
        table { width: 100%; border-collapse: collapse; }
        th, td { border: 1px solid #999; padding: 3px 4px; text-align: left; vertical-align: top; }
        th { background: #eee; }
        .rows { table-layout: fixed; font-size: {{ $layout['fontSize'] }}pt; line-height: 1.2; }
        .rows th, .rows td { word-wrap: break-word; }
        .kpi { margin: 6px 0; }
        .kpi td { border: none; padding: 2px 6px 2px 0; }
        .kpi .value { font-weight: bold; }
        .note { font-weight: bold; }
    </style>
</head>
<body>
    <h1>{{ $title }}</h1>
    <p>{{ __('report.export.generated_at') }}: {{ $generatedAt }}</p>
    <p>{{ __('report.export.filter') }}: {{ $filter }}</p>
    @foreach ($notes ?? [] as $note)
        <p class="note">{{ $note }}</p>
    @endforeach

    @if (count($kpi) > 0)
        <table class="kpi">
            @foreach ($kpi as $label => $value)
                <tr>
                    <td>{{ $label }}</td>
                    <td class="value">{{ $value }}</td>
                </tr>
            @endforeach
        </table>
    @endif

    <table class="rows">
        <tr>
            @foreach ($columns as $column)
                <th style="width: {{ $layout['widths'][$loop->index] }}%">{{ $column }}</th>
            @endforeach
        </tr>
    </table>
    @foreach (array_chunk($rows, $tableRows) as $tablePart)
        <table class="rows">
            @foreach ($tablePart as $row)
                <tr>
                    @foreach ($row as $cell)
                        <td @if ($loop->parent->first) style="width: {{ $layout['widths'][$loop->index] }}%" @endif>{{ $cell }}</td>
                    @endforeach
                </tr>
            @endforeach
        </table>
    @endforeach
</body>
</html>
