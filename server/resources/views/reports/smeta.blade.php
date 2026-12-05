<!DOCTYPE html>
<html lang="ru">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Смета {{ $report['project']['number'] ?? 'Без номера' }}</title>

  @php
    $compactReportUrl = static function (?string $url): array {
      $url = trim((string) $url);
      if ($url === '') {
        return ['href' => '', 'label' => ''];
      }

      $parts = parse_url($url);
      if ($parts === false || empty($parts['host'])) {
        return ['href' => $url, 'label' => \Illuminate\Support\Str::limit($url, 64)];
      }

      $blockedParams = [
        'hhtmfrom', 'query', 'context',
        'utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term',
        'yclid', 'gclid', 'fbclid', 'at', 'ref', 'referrer', 'from',
      ];
      $query = [];
      if (!empty($parts['query'])) {
        parse_str($parts['query'], $query);
        foreach (array_keys($query) as $key) {
          if (in_array(mb_strtolower((string) $key), $blockedParams, true)) {
            unset($query[$key]);
          }
        }
      }

      $scheme = $parts['scheme'] ?? 'https';
      $host = $parts['host'];
      $port = isset($parts['port']) ? ':' . $parts['port'] : '';
      $path = $parts['path'] ?? '';
      $fragment = isset($parts['fragment']) ? '#' . $parts['fragment'] : '';
      $cleanQuery = !empty($query) ? '?' . http_build_query($query) : '';
      $href = "{$scheme}://{$host}{$port}{$path}{$cleanQuery}{$fragment}";

      $displayHost = preg_replace('/^www\./i', '', $host);
      $displayPath = $path;
      if (preg_match('#^/vacancy/\d+#', $path, $matches)) {
        $displayPath = $matches[0];
      } elseif (mb_strlen($path) > 46) {
        $segments = array_values(array_filter(explode('/', trim($path, '/'))));
        $lastSegment = $segments ? end($segments) : '';
        $displayPath = $lastSegment ? '/.../' . $lastSegment : '';
      }

      $label = \Illuminate\Support\Str::limit($displayHost . $displayPath, 72);

      return ['href' => $href, 'label' => $label];
    };
  @endphp

  <style>
    /* =========================
       DOMPDF • A4 • STABLE PAGE BREAKS
       ========================= */

    @page {
      size: A4;
      margin: 15mm 10mm 18mm 25mm; /* top right bottom left */
    }

    body {
      font-family: "DejaVu Sans", sans-serif;
      font-size: 10.4pt;
      line-height: 1.35;
      color: #111;
      background: #fff;
    }

    /* Helpers */
    .muted { color:#606060; }
    .mono { font-family:"DejaVu Sans Mono","Courier New",monospace; }
    .nowrap { white-space: nowrap; }
    .text-right { text-align:right; }
    .text-center { text-align:center; }
    .bold { font-weight:700; }
    .small { font-size:9pt; }
    .hr { height:1px; background:#d7d7d7; margin:4mm 0; }

    .container { width:100%; }

    /* Page control */
    .page-break { page-break-after: always; }
    .keep-with-next { page-break-after: avoid; }
    .no-break { page-break-inside: avoid; }

    /* ---------------- Header ---------------- */
    .header {
      margin: 0 0 5mm 0;
      padding: 0 0 3.5mm 0;
      border-bottom: 1px solid #ddd;
      page-break-after: avoid;
      page-break-inside: avoid;
    }

    .header-table {
      width: 100%;
      border-collapse: collapse;
      table-layout: fixed;
    }
    .header-table td { vertical-align: top; }
    .qr-block {
      width: 140px;
      text-align: center;
    }
    .qr-label {
      font-size: 9px;
      color: #555;
      margin-top: 4px;
      line-height: 1.3;
    }
    .title-block {
      text-align: center;
    }
    .title-block .title {
      font-size: 16px;
      font-weight: bold;
    }
    .title-block .subtitle {
      font-size: 11px;
      color: #666;
      margin-top: 3px;
    }
    .meta-block {
      width: 220px;
      text-align: right;
      font-size: 9px;
      color: #444;
      line-height: 1.35;
    }

    .info-row {
      display: table;
      width: 100%;
      table-layout: fixed;
      padding: 1.1mm 0;
      border-bottom: 1px dotted #e1e1e1;
    }
    .info-row:last-child { border-bottom: none; }

    .info-label, .info-value { display: table-cell; vertical-align: top; }
    .info-label { width: 25%; font-weight: 700; color:#222; }
    .info-value { width: 75%; text-align: left; color:#111; }

    /* ------------- Section titles ------------- */
    .section-title {
      font-size: 11pt;
      font-weight: 800;
      margin: 4mm 0 2mm 0;
      padding-left: 3.2mm;
      border-left: 2mm solid #4a4a4a;
      page-break-after: avoid;
    }

    .section-subtitle {
      font-size: 10pt;
      font-weight: 600;
      color: #333;
      margin: 3mm 0 1.8mm 0;
      padding-left: 2mm;
      border-left: 1.5mm solid #999;
      page-break-after: avoid;
    }

    /* ---------------- Tables ---------------- */
    table {
      width: 100%;
      border-collapse: collapse;
      margin: 0 0 3.0mm 0;
      font-size: 9.2pt;
      page-break-inside: auto;
      break-inside: auto;
    }

    thead { display: table-header-group; }
    tfoot { display: table-footer-group; }
    thead, thead tr { page-break-inside: avoid; page-break-after: avoid; }

    .table-nobreak {
      page-break-inside: avoid;
      break-inside: avoid;
    }

    th, td {
      border: 1px solid #d7d7d7;
      padding: 1.6mm 2.0mm;
      vertical-align: top;
      line-height: 1.12;
    }

    th {
      background: #f0f0f0;
      border-color: #c9c9c9;
      font-weight: 800;
      color: #000;
      text-align: left;
      word-break: normal;
      overflow-wrap: normal;
    }

    td { word-break: break-word; overflow-wrap: anywhere; }

    tbody tr:nth-child(even) { background: #fbfbfb; }
    tfoot tr { background:#efefef; font-weight:800; }
    tfoot td {
      border-top: 1.2px solid #9a9a9a;
      border-bottom: 1.2px solid #9a9a9a;
      padding-top: 2mm;
      padding-bottom: 2mm;
    }

    /* Allow DOMPDF to break table by rows; keep single row intact */
    tr { page-break-inside: avoid; page-break-after: auto; }

    /* ---------------- Summary card ---------------- */
    .summary-wrap {
      border: 1px solid #d7d7d7;
      border-left: 4px solid #111;
      background: #fff;
      padding: 3.5mm 4mm;
      margin: 0 0 5mm 0;
      page-break-inside: avoid;
    }

    .summary-title {
      font-size: 10.5pt;
      font-weight: 800;
      text-transform: uppercase;
      letter-spacing: .4px;
      margin-bottom: 3mm;
    }

    .summary-table {
      width: 100%;
      border-collapse: collapse;
      margin: 0;
      font-size: 9.6pt;
    }

    .summary-table td {
      border: none;
      border-bottom: 1px solid #e6e6e6;
      padding: 1.8mm 0;
      background: transparent;
    }
    .summary-table tr:last-child td { border-bottom: none; }

    .summary-table .label { color:#222; }
    .summary-table .value {
      text-align: right;
      font-weight: 800;
      font-family: "DejaVu Sans Mono","Courier New",monospace;
      white-space: nowrap;
    }

    .summary-grand {
      margin-top: 3.5mm;
      padding-top: 3.5mm;
      border-top: 2px solid #111;
      display: table;
      width: 100%;
      table-layout: fixed;
    }

    .summary-grand .grand-label,
    .summary-grand .grand-value {
      display: table-cell;
      vertical-align: baseline;
    }

    .summary-grand .grand-label { font-size: 11pt; font-weight: 800; }
    .summary-grand .grand-value {
      font-size: 12.5pt;
      font-weight: 900;
      text-align: right;
      font-family: "DejaVu Sans Mono","Courier New",monospace;
      white-space: nowrap;
    }

    /* --- Compact mode: summary card --- */
    .summary-wrap.compact {
      padding: 2.5mm 3mm;
      margin-bottom: 3.5mm;
    }
    .summary-wrap.compact .summary-title {
      font-size: 9.5pt;
      margin-bottom: 2mm;
    }
    .summary-wrap.compact .summary-table {
      font-size: 9pt;
    }
    .summary-wrap.compact .summary-table td {
      padding: 1.2mm 0;
    }
    .summary-wrap.compact .summary-grand {
      margin-top: 2.5mm;
      padding-top: 2.5mm;
    }
    .summary-wrap.compact .grand-label {
      font-size: 10pt;
    }
    .summary-wrap.compact .grand-value {
      font-size: 11.5pt;
    }

    /* ---------------- Cards / detail blocks ---------------- */
    .card {
      border: 1px solid #d7d7d7;
      border-left: 3px solid #9a9a9a;
      background: #fff;
      padding: 3mm 4mm;
      margin: 3mm 0 4mm 0;
      /* IMPORTANT: DO NOT force no-break globally. Let DOMPDF split if needed. */
      page-break-inside: auto;
    }

    .card-title {
      font-weight: 800;
      font-size: 9pt;
      text-transform: uppercase;
      letter-spacing: .35px;
      margin-bottom: 2.5mm;
      page-break-after: avoid;
    }

    .card-body {
      font-size: 8.6pt;
      line-height: 1.18;
      white-space: pre-wrap;
      word-wrap: break-word;
    }

    .card-body.rich-text {
      white-space: normal;
    }

    .card-body.rich-text p {
      margin: 0 0 1.4mm 0;
    }

    .card-body.rich-text ul,
    .card-body.rich-text ol {
      margin: 0 0 1.2mm 0;
      padding-left: 4.5mm;
    }

    .card-body.rich-text li {
      margin: 0 0 0.8mm 0;
    }

    .detail-block {
      font-size: 9.2pt;
      line-height: 1.25;
      background: #f6f6f6;
      padding: 2.4mm 3mm;
      border: 1px solid #e1e1e1;
      border-left: 3px solid #9a9a9a;
      margin-top: 2mm;
      page-break-inside: auto;
    }
    .detail-block div { margin: 0.6mm 0; }
    .detail-block strong { font-weight: 800; }

    /* ---------------- Totals ---------------- */
    .totals-section {
      margin-top: 6mm;
      border: 1px solid #d7d7d7;
      border-left: 4px solid #111;
      background: #fff;
      padding: 5mm 5mm;
      page-break-inside: avoid; /* keep totals intact if possible */
    }

    .totals-head {
      display: table;
      width: 100%;
      table-layout: fixed;
      margin-bottom: 2.5mm;
    }

    .totals-head .title,
    .totals-head .meta {
      display: table-cell;
      vertical-align: baseline;
    }

    .totals-head .title {
      font-size: 10.5pt;
      font-weight: 800;
      text-transform: uppercase;
      letter-spacing: .4px;
    }

    .totals-head .meta {
      text-align: right;
      color: #606060;
      font-size: 9pt;
    }

    .totals-grid {
      display: table;
      width: 100%;
      table-layout: fixed;
      margin-top: 3.5mm;
    }

    .totals-grid .col {
      display: table-cell;
      vertical-align: top;
      width: 50%;
    }
    .totals-grid .col:first-child { padding-right: 6mm; }
    .totals-grid .col:last-child { padding-left: 6mm; }

    .total-row {
      display: table;
      width: 100%;
      table-layout: fixed;
      padding: 2.1mm 0;
      border-bottom: 1px solid #e6e6e6;
      font-size: 9.6pt;
    }

    .total-row span {
      display: table-cell;
      vertical-align: top;
    }

    .total-row span:last-child {
      text-align: right;
      font-weight: 800;
      font-family: "DejaVu Sans Mono","Courier New",monospace;
      white-space: nowrap;
    }

    .total-final {
      margin-top: 4mm;
      padding-top: 4mm;
      border-top: 2px solid #111;
      display: table;
      width: 100%;
      table-layout: fixed;
    }

    .total-final .label,
    .total-final .value {
      display: table-cell;
      vertical-align: baseline;
    }

    .total-final .label { font-size: 11pt; font-weight: 900; }
    .total-final .value {
      text-align: right;
      font-size: 13.5pt;
      font-weight: 900;
      font-family: "DejaVu Sans Mono","Courier New",monospace;
      white-space: nowrap;
    }

    /* --- Compact mode: totals section --- */
    .totals-section.compact {
      padding: 3.5mm 4mm;
      margin-top: 4mm;
    }
    .totals-section.compact .totals-head {
      margin-bottom: 1.5mm;
    }
    .totals-section.compact .totals-head .title {
      font-size: 9.5pt;
    }
    .totals-section.compact .totals-grid {
      margin-top: 2mm;
    }
    .totals-section.compact .total-row {
      padding: 1.4mm 0;
      font-size: 9pt;
    }
    .totals-section.compact .total-final {
      margin-top: 2.5mm;
      padding-top: 2.5mm;
    }
    .totals-section.compact .total-final .label {
      font-size: 10pt;
    }
    .totals-section.compact .total-final .value {
      font-size: 12pt;
    }
    .totals-section.compact .total-words {
      margin-top: 2.5mm;
      font-size: 9.5pt;
      line-height: 1.4;
    }

    /* Small tables */
    .positions-table { font-size: 9pt; }
    .positions-table th { font-size: 9pt; }
    .positions-table td { font-size: 9pt; padding: 1.3mm 1.8mm; }

    /* Signature */
    .signatures {
      margin-top: 8mm;
      display: table;
      width: 100%;
      table-layout: fixed;
      font-size: 9.8pt;
      page-break-inside: avoid;
    }
    .signatures .col { display: table-cell; vertical-align: top; width: 50%; }
    .signatures .col:first-child { padding-right: 10mm; }
    .signatures .col:last-child { padding-left: 10mm; }

    .sign-line {
      margin-top: 8mm;
      border-top: 1px solid #000;
      padding-top: 2mm;
      font-weight: 700;
    }

   /* =========================
   REPORT HEADER (premium / dompdf-friendly)
   ========================= */

/* =========================
   TOPBAR / VERIFY HEADER
   ========================= */

.topbar-table {
  width: 100%;
  border-collapse: collapse;
  table-layout: fixed;
  margin: 0 0 3mm 0;
  border: none;
}

.topbar-table,
.topbar-table tr,
.topbar-table td {
  border: none !important;
  background: transparent;
}

.topbar-brand {
  margin: 0 0 1.8mm 0;
  padding: 0 0 1.2mm 0;
  font-size: 7.6pt;
  line-height: 1.2;
  color: #666;
  border-bottom: 0.35mm solid #d9d9d9;
}

.topbar-brand .brand-name {
  font-weight: 800;
  font-size: 8.2pt;
  letter-spacing: 0.35px;
  color: #222;
  text-transform: uppercase;
}

.topbar-brand .brand-sep,
.topbar-brand .brand-dot {
  color: #9a9a9a;
  padding: 0 1mm;
}

.topbar-brand .brand-text {
  color: #666;
  font-weight: 400;
}

.topbar-brand .brand-link {
  color: #4d4d4d;
  text-decoration: none;
  border-bottom: 0.2mm solid #bcbcbc;
}

.topbar-brand .brand-link:hover {
  text-decoration: none;
}

.topbar-table td {
  vertical-align: middle;
  padding: 0;
}

/* QR */
.topbar-qr {
  width: 18mm;
  padding-right: 3.2mm;
}

.qr-img {
  display: block;
  width: 16mm;
  height: 16mm;
}

.topbar-explain {
  padding-top: 1.2mm;
  padding-right: 4mm;
}

.topbar-text {
  font-size: 7.9pt;
  line-height: 1.12;
  color: #2f2f2f;
  text-align: left;
}

.topbar-text strong {
  font-weight: 800;
  color: #222;
}

.topbar-text .mono-small {
  font-family: "DejaVu Sans Mono","Courier New",monospace;
  font-size: 7.8pt;
  color: #333;
}

.topbar-text .verify-link {
  display: inline-block;
  margin-top: 0.6mm;
  font-size: 7.6pt;
  color: #5c5c5c;
  text-decoration: none;
  border-bottom: 0.2mm solid #c7c7c7;
}

.topbar-meta {
  width: 36mm;
  text-align: right;
  padding-top: 0.8mm;
}

.meta-lines {
  font-size: 7.7pt;
  line-height: 1.08;
  color: #666;
}

.meta-lines div {
  margin-bottom: 1mm;
}

.k {
  color: #777;
  font-size: 7.7pt;
}

.k b {
  color: #222;
  font-weight: 800;
}
  </style>
</head>

<body>
  <div class="container">
  @php
    $verificationCode = !empty($documentToken) ? (string)$documentToken : null;
    $publicVerifyBaseUrl = rtrim((string) config('app.public_verify_base_url'), '/');
    $verificationUrl = $verificationCode ? ($publicVerifyBaseUrl . '/v/' . $verificationCode) : null;
    $reportSettings = is_array($reportSettings ?? null)
      ? $reportSettings
      : (is_array($report['report_settings'] ?? null) ? $report['report_settings'] : []);
    $label = static fn (string $path, string $default): string => (string) data_get($reportSettings, $path, $default);
    $showMethodologySection = (bool) data_get($reportSettings, 'estimate_report.show_methodology_section', true);
  @endphp

  <div class="topbar-brand">
  <span class="brand-name">ПРИЗМА</span>
  <span class="brand-sep">—</span>
  <span class="brand-text">цифровая система расчета</span>
  <span class="brand-dot">•</span>
  <a class="brand-link" href="https://prismcore.ru">prismcore.ru</a>
</div>

<table class="topbar-table">
  <tr>
    <td class="topbar-qr">
      <img src="{{ $qrSvg }}" class="qr-img" />
    </td>

    <td class="topbar-explain">
      <div class="topbar-text">
  <strong>Проверка подлинности:</strong>
  <span class="mono-small">0yo9xkyb7h</span><br>
  <a class="verify-link" href="{{ $verificationUrl }}">verify.prismcore.ru</a>
</div>
    </td>

    <td class="topbar-meta">
      <div class="meta-lines">
        <div><span class="k">Дата: <b>{{ $revisionDate ?? '20.01.2026' }}</b></span></div>
        <div><span class="k">Hash: <span class="mono-small">{{ $snapshotHashShort ?? '09c0dff2...769bc59d' }}</span></span></div>
        <div><span class="k">Версия: <b>1</b></span></div>
      </div>
    </td>
  </tr>
</table>


  <!-- TITLE AREA -->
  <div class="title-area">
    <div class="left">
      <div class="appendix">
        <span class="muted">{{ $label('estimate_report.appendix_label', 'Приложение № 1') }}</span><br />
        {{ $label('estimate_report.document_context_label', 'к экспертному заключению') }}
      </div>
    </div>

    <div class="center">
      <h1>{{ $label('estimate_report.title', 'Расчёт стоимости материалов и работ') }}</h1>
    </div>

    <div class="right" style="text-align:right;">
      <div class="appendix">
        <span class="muted">{{ $label('estimate_report.calculation_date_label', 'Дата расчёта') }}:</span><br />
        <span class="bold nowrap">{{ $revisionDate ?? date('d.m.Y') }}</span>
      </div>
    </div>
  </div>

  <!-- REQUISITES -->
  <div class="header-info">
    <div class="grid">
      <div class="col">
        <div class="info-row">
          <span class="info-label">{{ $label('common.project_label', 'Проект (дело)') }}:</span>
          <span class="info-value">{{ $report['project']['number'] ?? '—' }}</span>
        </div>
        <div class="info-row">
          <span class="info-label">{{ $label('common.object_label', 'Объект') }}:</span>
          <span class="info-value">{{ $report['project']['address'] ?? '—' }}</span>
        </div>
      </div>

      <div class="col">
        <div class="info-row">
          <span class="info-label">{{ $label('common.executor_label', 'Эксперт') }}:</span>
          <span class="info-value">{{ $report['project']['expert_name'] ?? '—' }}</span>
        </div>
      </div>
    </div>
  </div>

</div>


    {{--
      Compact-mode heuristic for semantic summary blocks.
      DomPDF cannot detect remaining page space, so we estimate whether
      the document is "heavy" and likely to push summary blocks near
      page boundaries. When total content row count is high, the final
      totals section (rendered after all tables) gets compact mode.
      The summary card at the top of the document rarely needs it,
      but we respect an explicit flag if passed from the controller.
    --}}
    @php
      $rowCount = count($report['positions'] ?? [])
                + count($report['plates'] ?? [])
                + count($report['edges'] ?? [])
                + count($report['facades'] ?? [])
                + count($report['labor_works'] ?? [])
                + count($report['operations'] ?? [])
                + count($report['fittings'] ?? [])
                + count($report['expenses'] ?? []);

      // Summary card (top of page) — compact only when explicitly requested
      $summaryCompact = !empty($report['compact_summary']) || ($rowCount > 80);

      // Final totals (after all tables) — compact when the document is content-heavy
      $totalsCompact  = !empty($report['compact_totals'])  || ($rowCount > 35);
      $totalIsValid = ($report['totals']['total_is_valid'] ?? true) === true;
      $pricingIssuesCount = $report['totals']['pricing_issues_count'] ?? 0;
      $pricingIssueLabels = [
        'missing_price' => 'Цена не указана',
        'missing_sheet_dimensions' => 'Не указаны размеры листа',
        'zero_sheet_area' => 'Проверьте размеры листа',
        'price_not_pinned' => 'Цена взята из каталога',
        'unit_conversion_missing' => 'Не хватает параметров пересчёта цены',
        'insufficient_sources' => 'Недостаточно источников для выбранного метода',
      ];
    @endphp

    <!-- === 1A. СВОДНАЯ ТАБЛИЦА ИТОГОВ === -->
    <div class="summary-wrap{{ $summaryCompact ? ' compact' : '' }}">
      <div class="summary-title">{{ $label('estimate_report.summary_title', 'Сводные итоги') }}</div>

      <table class="summary-table table-nobreak">
        <tbody>
          <tr>
            <td class="label">{{ $label('estimate_report.materials_summary_label', 'Материалы (плиты + кромки)') }}</td>
            <td class="value">{{ number_format($report['totals']['materials_cost'] ?? 0, 2, ',', ' ') }}</td>
          </tr>
          @if($pricingIssuesCount > 0)
            <tr>
              <td class="label">Материалы с замечаниями к цене или размерам</td>
              <td class="value">{{ $pricingIssuesCount }}</td>
            </tr>
          @endif
          <tr>
            <td class="label">{{ $label('estimate_report.operations_summary_label', 'Операции') }}</td>
            <td class="value">{{ number_format($report['totals']['operations_cost'] ?? 0, 2, ',', ' ') }}</td>
          </tr>
          <tr>
            <td class="label">{{ $label('estimate_report.fittings_summary_label', 'Фурнитура/комплектующие') }}</td>
            <td class="value">{{ number_format($report['totals']['fittings_cost'] ?? 0, 2, ',', ' ') }}</td>
          </tr>
          <tr>
            <td class="label">{{ $label('estimate_report.labor_summary_label', 'Монтажно-демонтажные работы') }}</td>
            <td class="value">{{ number_format($report['totals']['labor_works_cost'] ?? 0, 2, ',', ' ') }}</td>
          </tr>
          <tr>
            <td class="label">{{ $label('estimate_report.expenses_summary_label', 'Накладные расходы') }}</td>
            <td class="value">{{ number_format($report['totals']['expenses_cost'] ?? 0, 2, ',', ' ') }}</td>
          </tr>
        </tbody>
      </table>

      <div class="summary-grand">
        <div class="grand-label">{{ $label('estimate_report.final_total_label', 'ИТОГО') }}</div>
        <div class="grand-value">
          @if($totalIsValid && ($report['totals']['grand_total'] ?? null) !== null)
            {{ number_format($report['totals']['grand_total'], 2, ',', ' ') }} руб.
          @else
            —
          @endif
        </div>
      </div>
    </div>

    <!-- === 2. ПОЗИЦИИ === -->
    @php
      $translateEdgeScheme = static function ($code) {
        $schemes = [
          'O' => 'Вкруг',
          '=' => 'Параллельно длине',
          '||' => 'Параллельно ширине',
          'L' => 'Г-образно',
          'П' => 'П-образно',
          'long_one' => 'Одна длинная сторона',
          'short_one' => 'Одна короткая сторона',
          'none' => '',
        ];
        return $schemes[$code]
          ?? \App\Services\EdgeProcessingService::ADDITIONAL_SCHEMES[$code][2]
          ?? ($code && $code !== '—' ? $code : '');
      };
    @endphp

    @if(!empty($report['positions']))
      <div class="section-title keep-with-next">{{ $label('estimate_report.details_section_title', 'Перечень деталей, принятых к расчёту') }}</div>
      <table class="positions-table">
        <thead>
          <tr>
            <th style="width: 35%;">Материал</th>
            <th class="text-center" style="width: 12%;">Размеры (мм)</th>
            <th class="text-right" style="width: 8%;">Кол-во</th>
            <th class="text-right" style="width: 15%;">Площадь (м²)</th>
            <th style="width: 30%;">Кромка</th>
          </tr>
        </thead>
        <tbody>
          @foreach($report['positions'] as $pos)
            @php
              // Skip facade positions — they have their own dedicated section
              if (($pos['kind'] ?? 'panel') === 'facade') continue;

              $width = $pos['width'] ?? 0;
              $length = $pos['length'] ?? 0;
              $qty = $pos['quantity'] ?? 0;
              $area = ($width / 1000) * ($length / 1000) * $qty;

              $detailName = $pos['custom_name'] ?? $pos['detail_type']['name'] ?? 'Деталь (без типа)';

              $materialName = $pos['material']['name']
                ?? $pos['material_name']
                ?? '(требуется указать материал)';

              $edgeScheme = $translateEdgeScheme($pos['edge_scheme'] ?? 'none');
            @endphp
            <tr>
              <td style="max-width: 200px;">
                {{ $materialName }}
                <em class="muted" style="font-size: 9pt;">({{ $detailName }})</em>
              </td>
              <td class="text-center">{{ $width > 0 && $length > 0 ? $width . '×' . $length : '—' }}</td>
              <td class="text-right">{{ $qty }}</td>
              <td class="text-right mono">{{ number_format($area, 2) }}</td>
              <td>{{ $edgeScheme }}</td>
            </tr>
          @endforeach
        </tbody>
      </table>
    @endif

    <!-- === 3. ПЛИТЫ === -->
    @if(!empty($report['plates']))
      <div class="section-title keep-with-next">{{ $label('estimate_report.plate_materials_section_title', 'Расчёт плитных материалов') }}</div>
      <table>
        <thead>
          <tr>
            <th style="width: 30%;">Материал</th>
            <th class="text-right" style="width: 12%;">Площадь м²</th>
            <th class="text-right" style="width: 8%;">Отходы</th>
            <th class="text-right" style="width: 12%;">С отходами</th>
            <th class="text-right" style="width: 8%;">Листов</th>
            <th class="text-right" style="width: 14%;">Цена/лист, руб.</th>
            <th class="text-right" style="width: 16%;">Итого, руб.</th>
          </tr>
        </thead>
        <tbody>
          @foreach($report['plates'] as $plate)
            @php
              $wasteCoeff = ($plate['waste_coeff'] ?? 1);
              $waste = round((($wasteCoeff - 1) * 100));
              $plateName = $plate['name'] ?? 'Материал не указан';
            @endphp
            <tr>
              <td style="max-width: 200px;">
                {{ $plateName }}
                @foreach($plate['pricing_issues'] ?? [] as $issue)
                  <br><small>{{ $pricingIssueLabels[$issue] ?? $issue }}</small>
                @endforeach
                @if(isset($plate['price_pin']))
                  @include('reports.partials.material_price_pin', ['pin' => $plate['price_pin']])
                @endif
                @if(!empty($plate['purchase_rule']))
                  @include('reports.partials.plate_purchase_rule', ['plate' => $plate])
                @endif
              </td>
              <td class="text-right mono">{{ number_format($plate['area_details'] ?? 0, 2) }}</td>
              <td class="text-right mono">{{ $waste }}%</td>
              <td class="text-right mono">{{ number_format($plate['area_with_waste'] ?? 0, 2) }}</td>
              <td class="text-right bold mono">{{ ($plate['purchase_rule']['mode'] ?? null) === 'by_area' ? '—' : ($plate['sheets_count'] ?? 0) }}</td>
              <td class="text-right mono nowrap">{{ ($plate['purchase_rule']['mode'] ?? null) === 'by_area' ? '—' : number_format($plate['price_per_sheet'] ?? 0, 2, ',', ' ') }}</td>
              <td class="text-right bold mono nowrap">{{ number_format($plate['total_cost'] ?? 0, 2, ',', ' ') }}</td>
            </tr>
          @endforeach
        </tbody>
        <tfoot>
          <tr>
            <td colspan="6" style="text-align: right; font-weight: bold; padding-right: 4mm;">Итого по разделу:</td>
            <td class="text-right bold mono">
              @php
                $platesTotal = 0;
                foreach ($report['plates'] as $plate) { $platesTotal += ($plate['total_cost'] ?? 0); }
              @endphp
              {{ number_format($platesTotal, 2, ',', ' ') }}
            </td>
          </tr>
        </tfoot>
      </table>
    @endif

    <!-- === 4. КРОМКИ === -->
    @if(!empty($report['edges']))
      <div class="section-title keep-with-next">{{ $label('estimate_report.edge_materials_section_title', 'Расчёт кромочного материала') }}</div>
      <table>
        <thead>
          <tr>
            <th style="width: 30%;">Материал</th>
            <th class="text-right" style="width: 12%;">Длина, м.п.</th>
            <th class="text-right" style="width: 8%;">Отходы</th>
            <th class="text-right" style="width: 12%;">С отходами</th>
            <th class="text-right" style="width: 14%;">Цена/м, руб.</th>
            <th class="text-right" style="width: 16%;">Итого, руб.</th>
          </tr>
        </thead>
        <tbody>
          @foreach($report['edges'] as $edge)
            @php
              $wasteCoeff = ($edge['waste_coeff'] ?? 1);
              $waste = round((($wasteCoeff - 1) * 100));
              $edgeName = $edge['name'] ?? 'Материал не указан';
            @endphp
            <tr>
              <td style="max-width: 200px;">
                {{ $edgeName }}
                @foreach($edge['pricing_issues'] ?? [] as $issue)
                  <br><small>{{ $pricingIssueLabels[$issue] ?? $issue }}</small>
                @endforeach
                @if(isset($edge['price_pin']))
                  @include('reports.partials.material_price_pin', ['pin' => $edge['price_pin']])
                @endif
                @if(!empty($edge['purchase']))
                  @include('reports.partials.material_order_quantity', ['purchase' => $edge['purchase'], 'required' => $edge['length_with_waste'], 'unit' => 'м'])
                @endif
              </td>
              <td class="text-right mono">{{ number_format($edge['length_linear'] ?? 0, 2) }}</td>
              <td class="text-right mono">{{ $waste }}%</td>
              <td class="text-right mono">{{ number_format($edge['length_with_waste'] ?? 0, 2) }}</td>
              <td class="text-right mono nowrap">{{ number_format($edge['price_per_unit'] ?? 0, 2, ',', ' ') }}</td>
              <td class="text-right bold mono nowrap">{{ number_format($edge['total_cost'] ?? 0, 2, ',', ' ') }}</td>
            </tr>
          @endforeach
        </tbody>
        <tfoot>
          <tr>
            <td colspan="5" style="text-align: right; font-weight: bold; padding-right: 4mm;">Итого по разделу:</td>
            <td class="text-right bold mono">
              @php
                $edgesTotal = 0;
                foreach ($report['edges'] as $edge) { $edgesTotal += ($edge['total_cost'] ?? 0); }
              @endphp
              {{ number_format($edgesTotal, 2, ',', ' ') }}
            </td>
          </tr>
        </tfoot>
      </table>
    @endif

    <!-- === 4.1 ФАСАДНЫЕ МАТЕРИАЛЫ === -->
    @if(!empty($report['facades']))
      <div class="section-title keep-with-next">Фасадные материалы</div>
      <table style="font-size: 9pt; line-height: 1.05;">
        <thead>
          <tr>
            <th style="width: 22%;">Спецификация</th>
            <th style="width: 10%;">Основа</th>
            <th class="text-right" style="width: 8%;">Толщ., мм</th>
            <th style="width: 12%;">Вид покрытия</th>
            <th class="text-right" style="width: 10%;">Площадь, м²</th>
            <th class="text-right" style="width: 12%;">Цена/м², руб.</th>
            <th style="width: 12%;">Метод</th>
            <th class="text-right" style="width: 14%;">Итого, руб.</th>
          </tr>
        </thead>
        <tbody>
          @foreach($report['facades'] as $facade)
            @php
              // Determine price method label from first position detail
              $methodLabel = 'один источник';
              $methodRange = '';
              $hasAggregated = false;
              foreach (($facade['position_details'] ?? []) as $pd) {
                  $pm = $pd['price_method'] ?? 'single';
                  $n = $pd['price_sources_count'] ?? 0;
                  // Only show aggregated label if method is not single AND there are actual sources
                  if ($pm !== 'single' && $n > 0) {
                      $hasAggregated = true;
                      $methodLabel = match($pm) {
                          'mean' => "среднее (n={$n})",
                          'median' => "медиана (n={$n})",
                          'trimmed_mean' => "усеч. средн. (n={$n})",
                          default => $pm,
                      };
                      if (!empty($pd['price_min']) && !empty($pd['price_max'])) {
                          $methodRange = number_format($pd['price_min'], 2, ',', ' ') . ' – ' . number_format($pd['price_max'], 2, ',', ' ');
                      }
                      break; // Use first aggregated position's info for group label
                  }
              }
            @endphp
            <tr>
              <td style="max-width: 200px;">{{ $facade['name'] ?? 'Фасад' }}</td>
              <td>{{ $facade['base_material_label'] ?? '—' }}</td>
              <td class="text-right mono">{{ $facade['thickness_mm'] ?? '—' }}</td>
              <td>{{ $facade['finish_name'] ?? '—' }}</td>
              <td class="text-right mono">{{ number_format($facade['area_total'] ?? 0, 2) }}</td>
              <td class="text-right mono nowrap">{{ number_format($facade['price_per_m2'] ?? 0, 2, ',', ' ') }}</td>
              <td style="font-size: 8.6pt;">
                {{ $methodLabel }}
                @if($methodRange)
                  <br><span style="color: #808080;">{{ $methodRange }}</span>
                @endif
              </td>
              <td class="text-right bold mono nowrap">{{ number_format($facade['total_cost'] ?? 0, 2, ',', ' ') }}</td>
            </tr>
          @endforeach
        </tbody>
        <tfoot>
          <tr>
            <td colspan="7" style="text-align: right; font-weight: bold; padding-right: 4mm;">Итого по разделу:</td>
            <td class="text-right bold mono">
              @php
                $facadesTotal = 0;
                foreach ($report['facades'] as $f) { $facadesTotal += ($f['total_cost'] ?? 0); }
              @endphp
              {{ number_format($facadesTotal, 2, ',', ' ') }}
            </td>
          </tr>
        </tfoot>
      </table>

      {{-- Per-facade position detail list --}}
      @php
        $allFacadePositions = [];
        foreach ($report['facades'] as $facade) {
            foreach (($facade['position_details'] ?? []) as $pd) {
                $pd['facade_name'] = $facade['name'] ?? 'Фасад';
                $pd['base_material_label'] = $facade['base_material_label'] ?? '—';
                $pd['thickness_mm'] = $facade['thickness_mm'] ?? '—';
                $pd['finish_name'] = $facade['finish_name'] ?? '—';
                $allFacadePositions[] = $pd;
            }
        }
      @endphp
      @if(!empty($allFacadePositions))
        <div style="margin-top: 3mm; font-size: 10pt; font-weight: 600;">Перечень фасадных деталей</div>
        <table style="font-size: 8.8pt; line-height: 1.05;">
          <thead>
            <tr>
              <th style="width: 30%;">Название</th>
              <th style="width: 15%;">Спецификация</th>
              <th class="text-center" style="width: 15%;">Размеры (Ш×В), мм</th>
              <th class="text-right" style="width: 8%;">Кол-во</th>
              <th class="text-right" style="width: 12%;">Площадь, м²</th>
              <th class="text-right" style="width: 20%;">Итого, руб.</th>
            </tr>
          </thead>
          <tbody>
            @foreach($allFacadePositions as $fp)
              @php
                $wRaw = $fp['width'] ?? 0;
                $lRaw = $fp['length'] ?? 0;
                $wFormatted = rtrim(rtrim(number_format((float)$wRaw, 2, '.', ''), '0'), '.');
                $lFormatted = rtrim(rtrim(number_format((float)$lRaw, 2, '.', ''), '0'), '.');
              @endphp
              <tr>
                <td>{{ $fp['detail_type'] ?? 'Фасад' }}</td>
                <td style="font-size: 8.6pt;">{{ $fp['facade_name'] }}</td>
                <td class="text-center">{{ $wFormatted }}×{{ $lFormatted }}</td>
                <td class="text-right">{{ $fp['quantity'] ?? 1 }}</td>
                <td class="text-right mono">{{ number_format($fp['area_m2'] ?? 0, 2) }}</td>
                <td class="text-right mono nowrap">{{ number_format($fp['total_cost'] ?? 0, 2, ',', ' ') }}</td>
              </tr>
            @endforeach
          </tbody>
        </table>
      @endif

      {{-- Grouped facade quote evidence (group by unique quote set + method) --}}
      @php
        $aggregatedGroups = [];
        foreach ($report['facades'] as $facade) {
            foreach (($facade['position_details'] ?? []) as $pd) {
                if (($pd['price_method'] ?? 'single') === 'single' || empty($pd['quotes'])) {
                    continue;
                }

                $pd['facade_name'] = $facade['name'] ?? 'Фасад';

                // Build order-independent signature for grouping
                $quotesForKey = array_map(function ($q) {
                    return [
                        'supplier_id' => $q['supplier_id'] ?? null,
                        'price_list_version_id' => $q['price_list_version_id'] ?? null,
                        'price_per_m2' => (float)($q['price_per_m2'] ?? 0),
                        'source_type' => $q['source_type'] ?? null,
                        'sha256' => $q['sha256'] ?? null,
                    ];
                }, $pd['quotes']);

                usort($quotesForKey, function ($a, $b) {
                    return strcmp(
                        json_encode($a, JSON_UNESCAPED_UNICODE),
                        json_encode($b, JSON_UNESCAPED_UNICODE)
                    );
                });

                $groupPayload = [
                    'price_method' => $pd['price_method'] ?? 'single',
                    'price_per_m2' => (float)($pd['price_per_m2'] ?? 0),
                    'price_min' => (float)($pd['price_min'] ?? 0),
                    'price_max' => (float)($pd['price_max'] ?? 0),
                    'quotes' => $quotesForKey,
                ];
                $groupKey = md5(json_encode($groupPayload, JSON_UNESCAPED_UNICODE));

                if (!isset($aggregatedGroups[$groupKey])) {
                    $aggregatedGroups[$groupKey] = [
                        'price_method' => $pd['price_method'] ?? 'single',
                        'price_per_m2' => $pd['price_per_m2'] ?? 0,
                        'price_min' => $pd['price_min'] ?? null,
                        'price_max' => $pd['price_max'] ?? null,
                        'price_sources_count' => $pd['price_sources_count'] ?? count($pd['quotes']),
                        'quotes' => $pd['quotes'],
                        'positions_map' => [],
                    ];
                }

                $positionKey = !empty($pd['position_id'])
                    ? 'pos:' . $pd['position_id']
                    : md5(implode('|', [
                        $pd['facade_name'] ?? 'Фасад',
                        $pd['detail_type'] ?? 'Фасад',
                        $pd['width'] ?? 0,
                        $pd['length'] ?? 0,
                        $pd['quantity'] ?? 1,
                        $pd['area_m2'] ?? 0,
                        $pd['total_cost'] ?? 0,
                    ]));

                if (!isset($aggregatedGroups[$groupKey]['positions_map'][$positionKey])) {
                    $aggregatedGroups[$groupKey]['positions_map'][$positionKey] = [
                        'facade_name' => $pd['facade_name'] ?? 'Фасад',
                        'detail_type' => $pd['detail_type'] ?? 'Фасад',
                        'width' => $pd['width'] ?? 0,
                        'length' => $pd['length'] ?? 0,
                        'quantity' => $pd['quantity'] ?? 1,
                        'area_m2' => $pd['area_m2'] ?? 0,
                        'total_cost' => $pd['total_cost'] ?? 0,
                    ];
                }
            }
        }

        foreach ($aggregatedGroups as &$group) {
            $group['positions'] = array_values($group['positions_map']);
            unset($group['positions_map']);
        }
        unset($group);
      @endphp
      @if(false && !empty($aggregatedGroups))
        <div style="margin-top: 4mm; font-size: 10pt; font-weight: 600;">Котировки фасадов по группам позиций</div>
        <div style="font-size: 8.6pt; color: #606060; margin-bottom: 2mm;">
          Детализация ценовых источников для групп позиций с одинаковым набором котировок и методом агрегации.
        </div>
        @foreach($aggregatedGroups as $aggGroup)
          <div style="font-size: 9pt; font-weight: 500; margin-top: 2mm; margin-bottom: 1mm;">
            @php
              $mLabel = match($aggGroup['price_method']) {
                  'mean' => 'Среднее',
                  'median' => 'Медиана',
                  'trimmed_mean' => 'Усеч. среднее',
                  default => $aggGroup['price_method'],
              };
            @endphp
            {{ $mLabel }} из {{ $aggGroup['price_sources_count'] ?? count($aggGroup['quotes']) }} источников
            → {{ number_format($aggGroup['price_per_m2'] ?? 0, 2, ',', ' ') }} руб./м²
            @if(!empty($aggGroup['price_min']) && !empty($aggGroup['price_max']))
              ({{ number_format($aggGroup['price_min'], 2, ',', ' ') }} – {{ number_format($aggGroup['price_max'], 2, ',', ' ') }})
            @endif
          </div>

          {{-- @if(!empty($aggGroup['positions']))
            <table style="font-size: 8.6pt;">
              <thead>
                <tr>
                  <th style="width: 28%;">Фасад</th>
                  <th style="width: 24%;">Деталь</th>
                  <th class="text-center" style="width: 14%;">Размеры, мм</th>
                  <th class="text-right" style="width: 10%;">Кол-во</th>
                  <th class="text-right" style="width: 12%;">Площадь, м²</th>
                  <th class="text-right" style="width: 12%;">Сумма, руб.</th>
                </tr>
              </thead>
              <tbody>
                @foreach($aggGroup['positions'] as $gp)
                  <tr>
                    <td>{{ $gp['facade_name'] }}</td>
                    <td>{{ $gp['detail_type'] }}</td>
                    <td class="text-center">{{ $gp['width'] }}×{{ $gp['length'] }}</td>
                    <td class="text-right">{{ $gp['quantity'] }}</td>
                    <td class="text-right mono">{{ number_format($gp['area_m2'] ?? 0, 4) }}</td>
                    <td class="text-right mono nowrap">{{ number_format($gp['total_cost'] ?? 0, 2, ',', ' ') }}</td>
                  </tr>
                @endforeach
              </tbody>
            </table>
          @endif --}}

          <table style="font-size: 8.6pt; line-height: 1.05;">
            <thead>
              <tr>
                <th style="width: 20%;">Поставщик</th>
                <th style="width: 18%;">Прайс-лист</th>
                <th class="text-right" style="width: 12%;">Цена/м²</th>
                <th style="width: 12%;">Тип</th>
                <th style="width: 16%;">Файл / URL</th>
                <th style="width: 10%;">Дата</th>
                <th style="width: 12%;">SHA-256</th>
              </tr>
            </thead>
            <tbody>
              @foreach($aggGroup['quotes'] as $q)
                <tr>
                  <td>{{ $q['supplier_name'] ?? '—' }}</td>
                  <td>{{ $q['price_list_name'] ?? '—' }} (v{{ $q['version_number'] ?? '?' }})</td>
                  <td class="text-right mono">{{ number_format($q['price_per_m2'] ?? 0, 2, ',', ' ') }}</td>
                  <td>
                    @php
                      $stLabel = match($q['source_type'] ?? '') {
                          'file' => 'Файл',
                          'url' => 'URL',
                          'manual' => 'Ручной',
                          default => '—',
                      };
                    @endphp
                    {{ $stLabel }}
                  </td>
                  <td style="max-width: 120px; word-break: break-all; font-size: 8pt;">
                    @if(!empty($q['source_url']))
                      @php $sourceLink = $compactReportUrl($q['source_url']); @endphp
                      <a href="{{ $sourceLink['href'] }}">{{ $sourceLink['label'] }}</a>
                    @elseif(!empty($q['original_filename']))
                    @if(!empty($q['price_list_version_id']) && ($q['source_type'] ?? '') === 'file' && !empty($documentToken))
                        <a href="{{ $publicVerifyBaseUrl . '/public/price-file/' . $q['price_list_version_id'] . '/' . $documentToken }}">{{ $q['original_filename'] }}</a>
                    @else
                        {{ $q['original_filename'] }}
                    @endif
                    @else
                      —
                    @endif
                  </td>
                  <td style="font-size: 8pt;">{{ $q['effective_date'] ?? ($q['captured_at'] ?? '—') }}</td>
                  <td class="mono" style="font-size: 7pt; word-break: break-all;">
                    @if(!empty($q['sha256']))
                      {{ substr($q['sha256'], 0, 16) }}…
                    @else
                      —
                    @endif
                  </td>
                </tr>
                @if(!empty($q['supplier_article']) || !empty($q['supplier_category']))
                <tr>
                  <td colspan="7" style="font-size: 7.5pt; color: #808080; padding-top: 0; padding-bottom: 2px;">
                    @if(!empty($q['supplier_article']))
                      Артикул: {{ $q['supplier_article'] }}
                    @endif
                    @if(!empty($q['supplier_category']))
                      @if(!empty($q['supplier_article'])) · @endif
                      Категория: {{ $q['supplier_category'] }}
                    @endif
                    @if(!empty($q['supplier_description']))
                      @if(!empty($q['supplier_article']) || !empty($q['supplier_category'])) · @endif
                      {{ \Illuminate\Support\Str::limit($q['supplier_description'], 80) }}
                    @endif
                  </td>
                </tr>
                @endif
              @endforeach
            </tbody>
          </table>

          {{-- Mismatch flags warning for extended mode quotes --}}
          @php
            $mismatchQuotes = array_filter($aggGroup['quotes'], fn($q) => !empty($q['mismatch_flags']));
          @endphp
          @if(!empty($mismatchQuotes))
            @php
              $mismatchLabels = [
                  'facade_thickness_mm' => 'толщина',
                  'facade_cover_type' => 'тип покрытия',
                  'facade_class' => 'класс фасада',
                  'facade_base_type' => 'основа',
                  'facade_covering' => 'покрытие',
                  'facade_collection' => 'коллекция',
              ];
              $allFlags = [];
              foreach ($mismatchQuotes as $mq) {
                  foreach ($mq['mismatch_flags'] as $flag) {
                      $allFlags[$flag] = $mismatchLabels[$flag] ?? $flag;
                  }
              }
            @endphp
            <div style="margin-top: 2mm; padding: 2mm 3mm; background: #fff3cd; border: 1px solid #ffc107; border-radius: 2px; font-size: 8pt; color: #856404;">
              <strong>⚠ Внимание:</strong>
              при расчёте использованы котировки с несовпадающими признаками:
              <em>{{ implode(', ', array_values($allFlags)) }}</em>.
              Расчёт выполнен в расширенном (extended) режиме сопоставления.
            </div>
          @endif
        @endforeach
      @endif
    @endif

    <!-- === 4.5 Монтажно-демонтажные работы === -->
    @if(!empty($report['labor_works']))
      <div class="section-title keep-with-next">Монтажно-демонтажные работы</div>
      <table>
        <thead>
          <tr>
            <th style="width: 6%;">№</th>
            <th style="width: 33%;">Наименование</th>
            <th style="width: 18%;">Основание</th>
            <th class="text-right" style="width: 10%;">Норма, ч</th>
            <th class="text-right" style="width: 16%;">Нормо-час, руб./ч</th>
            <th class="text-right" style="width: 17%;">Сумма, руб.</th>
          </tr>
        </thead>
        <tbody>
          @php $laborWorkIndex = 1; @endphp
          @foreach($report['labor_works'] as $work)
            @php
              $rate = $work['rate_per_hour'] ?? 0;
              $amount = ($work['cost'] ?? 0);
            @endphp
            <tr>
              <td class="text-center">{{ $laborWorkIndex }}</td>
              <td style="max-width: 220px;">{{ $work['title'] ?? '—' }}</td>
              <td style="max-width: 140px;">{{ $work['basis'] ?? '—' }}</td>
              <td class="text-right mono">{{ number_format($work['hours'] ?? 0, 2, ',', ' ') }}</td>
              <td class="text-right mono">{{ number_format($rate, 2, ',', ' ') }}</td>
              <td class="text-right bold mono">{{ number_format($amount, 2, ',', ' ') }}</td>
            </tr>
            @php $laborWorkIndex++; @endphp
          @endforeach
        </tbody>
        <tfoot>
          <tr>
            <td colspan="3" style="text-align: right; font-weight: bold; padding-right: 4mm;">Всего часов:</td>
            <td class="text-right bold mono">
              @php
                $laborHoursTotal = 0;
                foreach ($report['labor_works'] as $work) { $laborHoursTotal += ($work['hours'] ?? 0); }
              @endphp
              {{ number_format($laborHoursTotal, 2, ',', ' ') }}
            </td>
            <td colspan="2"></td>
          </tr>
          <tr>
            <td colspan="5" style="text-align: right; font-weight: bold; padding-right: 4mm;">Итого по разделу:</td>
            <td class="text-right bold mono">
              @php
                $laborWorksTotal = 0;
                foreach ($report['labor_works'] as $work) { $laborWorksTotal += ($work['cost'] ?? 0); }
              @endphp
              {{ number_format($laborWorksTotal, 2, ',', ' ') }}
            </td>
          </tr>
        </tfoot>
      </table>
    @endif

    <!-- === 4.6 ДЕТАЛИЗАЦИЯ РАБОТ === -->
    @if(!empty($report['labor_works']))
      @foreach($report['labor_works'] as $work)
        @if(!empty($work['steps']))
          <div class="section-subtitle">Детализация: {{ $work['title'] }}</div>
          <table>
            <thead>
              <tr>
                <th style="width: 6%;">№</th>
                <th style="width: 42%;">Подоперация</th>
                <th style="width: 28%;">Объём</th>
                <th class="text-right" style="width: 24%;">Время, ч</th>
              </tr>
            </thead>
            <tbody>
              @php $stepIndex = 1; @endphp
              @foreach($work['steps'] as $step)
                <tr>
                  <td class="text-center">{{ $stepIndex }}</td>
                  <td style="max-width: 280px;">{{ $step['title'] ?? '—' }}</td>
                  <td style="max-width: 180px;">{{ $step['input_data'] ?? '—' }}</td>
                  <td class="text-right mono">{{ number_format($step['hours'] ?? 0, 2, ',', ' ') }}</td>
                </tr>
                @php $stepIndex++; @endphp
              @endforeach
            </tbody>
            <tfoot>
              <tr>
                <td colspan="3" style="text-align: right; font-weight: bold; padding-right: 4mm;">Итого по детализации:</td>
                <td class="text-right bold mono">
                  @php
                    $stepsTotal = 0;
                    foreach ($work['steps'] as $step) { $stepsTotal += ($step['hours'] ?? 0); }
                  @endphp
                  {{ number_format($stepsTotal, 2, ',', ' ') }}
                </td>
              </tr>
            </tfoot>
          </table>
        @endif
      @endforeach
    @endif

    <!-- === 5. ОПЕРАЦИИ === -->
    @if(!empty($report['operations']))
      <div class="section-title keep-with-next">Производственные операции</div>
      @if(($report['totals']['total_is_valid'] ?? true) === false)
        <div style="margin: 0 0 3mm 0; padding: 2mm 3mm; background: #fffbeb; border: 1px solid #f59e0b; color: #92400e; font-size: 12px;">
          В смете есть некорректные операции
        </div>
      @endif
      <table>
        <thead>
          <tr>
            <th style="width: 35%;">Наименование</th>
            <th class="text-right" style="width: 12%;">Кол-во</th>
            <th class="text-center" style="width: 8%;">Ед.</th>
            <th class="text-right" style="width: 14%;">Цена/ед, руб.</th>
            <th class="text-right" style="width: 16%;">Сумма, руб.</th>
          </tr>
        </thead>
        <tbody>
          @foreach($report['operations'] as $op)
            @php
              $opName = str_replace('не добавлено', 'отсутствует (не заявлено в исходных данных)', $op['name'] ?? 'Операция не указана');
              $opUnit = str_replace('не добавлено', 'отсутствует (не заявлено в исходных данных)', $op['unit'] ?? 'ед.');
            @endphp
            <tr>
              <td style="max-width: 220px;">
                {{ $opName }}
                @if(!empty($op['unit_mismatch']))
                  <div style="margin-top: 1mm; color: #92400e; font-size: 10px;">
                    Несовпадение единицы тарифа и расчёта
                  </div>
                @endif
                @if(is_array($op['pricing'] ?? null))
                  @include('reports.partials.operation_price_basis', ['pricing' => $op['pricing']])
                @endif
              </td>
              <td class="text-right bold mono">{{ $op['quantity'] ?? 0 }}</td>
              <td class="text-center">{{ $opUnit }}</td>
              <td class="text-right mono nowrap">{{ number_format($op['cost_per_unit'] ?? 0, 2, ',', ' ') }}</td>
              <td class="text-right bold mono nowrap">
                @if(array_key_exists('total_cost', $op) && $op['total_cost'] !== null)
                  {{ number_format($op['total_cost'], 2, ',', ' ') }}
                @else
                  —
                @endif
              </td>
            </tr>
          @endforeach
        </tbody>
        <tfoot>
          <tr>
            <td colspan="4" style="text-align: right; font-weight: bold; padding-right: 4mm;">Итого по разделу:</td>
            <td class="text-right bold mono">
              @php
                $operationsTotal = 0;
                foreach ($report['operations'] as $op) {
                  if (($op['is_valid'] ?? true) === true) {
                    $operationsTotal += ($op['total_cost'] ?? 0);
                  }
                }
              @endphp
              {{ number_format($operationsTotal, 2, ',', ' ') }}
            </td>
          </tr>
        </tfoot>
      </table>
    @endif

    @if(!empty($report['operation_exclusions']))
      <div class="section-title keep-with-next">Операции, не учтённые в проекте</div>
      <table>
        <thead>
          <tr>
            <th style="width: 40%;">Операция</th>
            <th>Причина</th>
            <th class="text-center" style="width: 14%;">Дата</th>
          </tr>
        </thead>
        <tbody>
          @foreach($report['operation_exclusions'] as $exclusion)
            <tr>
              <td>{{ $exclusion['operation_name'] ?? ('Операция #' . ($exclusion['operation_id'] ?? '')) }}</td>
              <td>{{ $exclusion['note'] ?? '' }}</td>
              <td class="text-center nowrap">{{ !empty($exclusion['excluded_at']) ? implode('.', array_reverse(explode('-', $exclusion['excluded_at']))) : '' }}</td>
            </tr>
          @endforeach
        </tbody>
      </table>
    @endif

    <!-- === 6. ФУРНИТУРА === -->
    @if(!empty($report['fittings']))
      <div class="section-title keep-with-next">Фурнитура и комплектующие</div>
      <table>
        <thead>
          <tr>
            <th style="width: 32%;">Наименование</th>
            <th style="width: 14%;">Артикул</th>
            <th class="text-right" style="width: 10%;">Кол-во</th>
            <th class="text-center" style="width: 8%;">Ед.</th>
            <th class="text-right" style="width: 12%;">Цена, руб.</th>
            <th class="text-right" style="width: 16%;">Сумма, руб.</th>
          </tr>
        </thead>
        <tbody>
          @foreach($report['fittings'] as $fitting)
            @php
              $fittingName = str_replace('не добавлено', 'отсутствует (не заявлено в исходных данных)', $fitting['name'] ?? 'Фурнитура не указана');
              $fittingArticle = str_replace('не добавлено', '—', $fitting['article'] ?? '—');
              $fittingUnit = str_replace('не добавлено', 'шт.', $fitting['unit'] ?? 'шт.');
            @endphp
            <tr>
              <td style="max-width: 180px;">
                {{ $fittingName }}
                @if(!empty($fitting['purchase']))
                  @include('reports.partials.material_order_quantity', ['purchase' => $fitting['purchase'], 'required' => $fitting['quantity'], 'unit' => $fittingUnit])
                @endif
              </td>
              <td class="mono small">{{ $fittingArticle }}</td>
              <td class="text-right mono">{{ number_format($fitting['quantity'] ?? 0, 1) }}</td>
              <td class="text-center">{{ $fittingUnit }}</td>
              <td class="text-right mono nowrap">{{ number_format($fitting['unit_price'] ?? 0, 2, ',', ' ') }}</td>
              <td class="text-right bold mono nowrap">{{ number_format($fitting['total_cost'] ?? 0, 2, ',', ' ') }}</td>
            </tr>
          @endforeach
        </tbody>
        <tfoot>
          <tr>
            <td colspan="5" style="text-align: right; font-weight: bold; padding-right: 4mm;">Итого по разделу:</td>
            <td class="text-right bold mono">
              @php
                $fittingsTotal = 0;
                foreach ($report['fittings'] as $fitting) { $fittingsTotal += ($fitting['total_cost'] ?? 0); }
              @endphp
              {{ number_format($fittingsTotal, 2, ',', ' ') }}
            </td>
          </tr>
        </tfoot>
      </table>
    @endif

    <!-- === 7. НАКЛАДНЫЕ РАСХОДЫ === -->
    @if(!empty($report['expenses']))
      <div class="section-title keep-with-next">Накладные расходы</div>
      <table>
        <thead>
          <tr>
            <th style="width: 45%;">Описание</th>
            <th style="width: 40%;">Примечание</th>
            <th class="text-right" style="width: 15%;">Сумма, руб.</th>
          </tr>
        </thead>
        <tbody>
          @foreach($report['expenses'] as $expense)
            @php
              $expenseType = str_replace('не добавлено', 'отсутствует (не заявлено в исходных данных)', $expense['type'] ?? 'Расход не указан');
              $expenseDesc = str_replace('не добавлено', '—', $expense['description'] ?? '—');
            @endphp
            <tr>
              <td style="max-width: 250px;">{{ $expenseType }}</td>
              <td style="max-width: 250px; font-size: 9pt; color: #606060;">{{ $expenseDesc }}</td>
              <td class="text-right bold mono nowrap">{{ number_format($expense['cost'] ?? 0, 2, ',', ' ') }}</td>
            </tr>
          @endforeach
        </tbody>
        <tfoot>
          <tr>
            <td colspan="2" style="text-align: right; font-weight: bold; padding-right: 4mm;">Итого по разделу:</td>
            <td class="text-right bold mono">
              @php
                $expensesTotal = 0;
                foreach ($report['expenses'] as $expense) { $expensesTotal += ($expense['cost'] ?? 0); }
              @endphp
              {{ number_format($expensesTotal, 2, ',', ' ') }}
            </td>
          </tr>
        </tfoot>
      </table>
    @endif

    <!-- === 8. ИТОГИ === -->
    <div class="totals-section{{ $totalsCompact ? ' compact' : '' }}">
      <div class="totals-head">
        <div class="title">{{ $label('estimate_report.final_cost_section_title', 'Итоговая стоимость') }}</div>
        <div class="meta">Валюта: руб.</div>
      </div>

      <div class="totals-grid">
        <div class="col">
          <div class="total-row">
            <span>Материалы (плиты + кромки + фасады):</span>
            <span>{{ number_format($report['totals']['materials_cost'] ?? 0, 2, ',', ' ') }}</span>
          </div>
          <div class="total-row">
            <span>Операции и работы:</span>
            <span>{{ number_format($report['totals']['operations_cost'] ?? 0, 2, ',', ' ') }}</span>
          </div>
          <div class="total-row">
            <span>Монтажно-демонтажные работы:</span>
            <span>{{ number_format($report['totals']['labor_works_cost'] ?? 0, 2, ',', ' ') }}</span>
          </div>
        </div>

        <div class="col">
          <div class="total-row">
            <span>Фурнитура и комплектующие:</span>
            <span>{{ number_format($report['totals']['fittings_cost'] ?? 0, 2, ',', ' ') }}</span>
          </div>
          <div class="total-row">
            <span>Накладные расходы:</span>
            <span>{{ number_format($report['totals']['expenses_cost'] ?? 0, 2, ',', ' ') }}</span>
          </div>
        </div>
      </div>

      <div class="total-final">
        <div class="label">{{ $label('estimate_report.final_total_label', 'ИТОГО') }}:</div>
        <div class="value">
          @if($totalIsValid && ($report['totals']['grand_total'] ?? null) !== null)
            {{ number_format($report['totals']['grand_total'], 2, ',', ' ') }} руб.
          @else
            —
          @endif
        </div>
      </div>

      @if($totalIsValid && !empty($report['totals']['grand_total']))
        <div class="total-words" style="margin-top: 4mm; font-size: 10pt; line-height: 1.6; color: #222;">
          <strong>{{ $label('estimate_report.amount_in_words_label', 'Прописью') }}:</strong> {{ ucfirst(\App\Helpers\NumberToWords::convert($report['totals']['grand_total'])) }}.
        </div>
      @endif
    </div>

    <!-- === PAGE BREAK BEFORE JUSTIFICATIONS (stabilize layout) === -->
    @if($showMethodologySection && !empty($report['profile_rate_justifications']) && is_array($report['profile_rate_justifications']))
      <div class="page-break"></div>

      @foreach($report['profile_rate_justifications'] as $justification)

        <!-- Split one huge block into multiple smaller blocks to avoid “holes” -->
        <div class="section-title">
          @if(($justification['rate_model'] ?? 'labor') === 'contractor')
            Обоснование стоимости 1 часа подрядных работ
          @else
            Обоснование стоимоимости 1 часа трудозатрат специалиста
          @endif
        </div>

        <div class="card no-break">
          <div class="card-title">Профиль</div>
          <div style="font-size: 9.8pt; line-height: 1.55;">
            <div><strong>{{ strtoupper($justification['profile_name'] ?? '—') }}</strong></div>
            @if(!empty($justification['region']))
              <div style="margin-top: 1mm;">Регион: <strong>{{ $justification['region'] }}</strong></div>
            @endif
            @if(!empty($justification['date']))
              <div style="margin-top: 1mm;">Дата фиксации ставки: <strong>{{ $justification['date'] }}</strong></div>
            @endif
          </div>
        </div>

          <div class="card no-break">
            <div class="card-title">Статистика и итоговая ставка</div>
              <div style="font-size: 9.2pt; line-height: 1.5;">
                <div>Использовано источников: <strong>{{ $justification['sources_count_used'] ?? count($justification['sources_stats'] ?? []) }}</strong></div>
              <div>Метод агрегации: <strong>{{ ucfirst($justification['aggregation_method_label'] ?? $justification['calculation_method'] ?? '—') }}</strong></div>
              <div>Модель: <strong>стоимость подрядных работ</strong></div>
              @if(!empty($justification['insufficient_data']))
                <div style="margin-top: 1.5mm; font-size: 10pt; color: #a94442;">
                  <strong>{{ $justification['additional_note'] ?? 'Недостаточно данных для определения ставки' }}</strong>
                </div>
              @else
                <div style="margin-top: 1.5mm; font-size: 10pt;">Базовая ставка оплаты труда: <strong>{{ number_format((float)($justification['base_rate'] ?? 0), 2, ',', ' ') }} руб./ч</strong></div>
                <div style="font-size: 10pt;">Итоговая подрядная ставка: <strong>{{ number_format((float)($justification['rate'] ?? 0), 2, ',', ' ') }} руб./ч</strong></div>
              @endif
            </div>
          </div>

          @if(($justification['rate_model'] ?? 'labor') === 'contractor' && !empty($justification['model_breakdown']))
            @php $bd = $justification['model_breakdown']; @endphp
            <div class="card no-break">
              <div class="card-title">Экономическое обоснование стоимости подрядных работ</div>
              <table style="width: 100%; margin-top: 1mm; font-size: 9pt;">
                <tbody>
                  <tr>
                    <td style="width: 65%;">Базовая ставка оплаты труда</td>
                    <td class="text-right mono" style="width: 35%; white-space: nowrap;"><strong>{{ number_format($bd['base_rate'] ?? 0, 2, ',', ' ') }} руб./ч</strong></td>
                  </tr>
                  <tr>
                    <td>Страховые начисления работодателя ({{ number_format((float)($justification['employer_insurance_rate_percent'] ?? 0), 1, ',', ' ') }}%)</td>
                    <td class="text-right mono" style="white-space: nowrap;">+ {{ number_format($bd['contrib_rate'] ?? 0, 2, ',', ' ') }} руб./ч</td>
                  </tr>
                  <tr style="background: #f6f6f6;">
                    <td>Нагруженная ставка труда</td>
                    <td class="text-right mono" style="white-space: nowrap;"><strong>{{ number_format($bd['loaded_labor_rate'] ?? 0, 2, ',', ' ') }} руб./ч</strong></td>
                  </tr>
                  <tr>
                    <td>Коэффициент загрузки <span style="white-space: nowrap;">({{ $justification['load_factor_calendar_hours'] }} / {{ $justification['load_factor_productive_hours'] }} = {{ number_format((float)($justification['load_factor_value'] ?? 0), 2, ',', ' ') }})</span></td>
                    <td class="text-right mono" style="white-space: nowrap;">&times; {{ number_format((float)($justification['load_factor_value'] ?? 0), 2, ',', ' ') }}</td>
                  </tr>
                  <tr style="background: #f6f6f6;">
                    <td>Себестоимость часа</td>
                    <td class="text-right mono" style="white-space: nowrap;"><strong>{{ number_format($bd['cost_rate'] ?? 0, 2, ',', ' ') }} руб./ч</strong></td>
                  </tr>
                  <tr>
                    <td>Плановая рентабельность ({{ number_format((float)($justification['planned_profitability_rate_percent'] ?? 0), 1, ',', ' ') }}%)</td>
                    <td class="text-right mono" style="white-space: nowrap;">+ {{ number_format($bd['profit_amount'] ?? 0, 2, ',', ' ') }} руб./ч</td>
                  </tr>
                  <tr style="background: #e8f5e9; font-size: 10pt;">
                    <td><strong>Итоговая рыночная стоимость 1 часа подрядных работ</strong></td>
                    <td class="text-right mono" style="white-space: nowrap;"><strong>{{ number_format($bd['final_rate'] ?? 0, 2, ',', ' ') }} руб./ч</strong></td>
                  </tr>
                </tbody>
              </table>
            </div>
          @endif

          @if(!empty($justification['methodology_text']))
            <div class="card">
              <div class="card-title">Методика</div>
              <div style="font-size: 9pt; line-height: 1.35; background: #f6f6f6; border: 1px solid #e1e1e1; padding: 2.5mm 3mm;">
                <strong>Метод {{ $justification['aggregation_method_label'] ?? $justification['calculation_method'] ?? 'расчёта' }}:</strong> {{ $justification['methodology_text'] }}
              </div>

              <div style="margin-top: 2mm; font-size: 9pt; line-height: 1.45; background: #f9f9f9; border: 1px solid #e1e1e1; padding: 2.5mm 3mm;">
                <strong>Расчёт:</strong>
                <div style="margin-top: 1mm;">{!! nl2br(e($justification['methodology_formula'] ?? 'Недостаточно данных для расчёта.')) !!}</div>
                @if(empty($justification['insufficient_data']))
                  <div style="margin-top: 1mm; font-size: 10pt;">
                    <strong>Принятая ставка: {{ number_format((float)($justification['rate'] ?? 0), 2, ',', ' ') }} руб./ч</strong>
                  </div>
                @endif
              </div>
            </div>
          @endif

          @if(!empty($justification['sources_stats']))
          <div class="card">
            <div class="card-title">Источники данных</div>

            <table style="width: 100%; margin-top: 1mm; font-size: 9pt;">
              <thead>
                <tr>
                  <th style="width: 6%; text-align: center;">№</th>
                  <th style="width: 34%;">Источник</th>
                  <th style="width: 18%;">Профиль</th>
                  <th style="width: 24%;">Зарплата / ставка</th>
                  <th style="width: 18%;">Дата / доказательство</th>
                </tr>
              </thead>
              <tbody>
                @php $sourceIndex = 1; @endphp
                @foreach($justification['sources_stats'] as $source)
                  <tr>
                    <td class="text-center">{{ $sourceIndex }}</td>
                    <td style="font-size: 8.5pt; line-height: 1.35;">
                      <div><strong>{{ $source['provider_title'] ?? $source['name'] ?? '—' }}</strong></div>
                      @if(!empty($source['vacancy_title']))
                        <div style="margin-top: 0.5mm;">Вакансия: {{ $source['vacancy_title'] }}</div>
                      @endif
                      @if(!empty($source['employer_name']))
                        <div>Работодатель: {{ $source['employer_name'] }}</div>
                      @endif
                    </td>
                    <td>{{ $justification['profile_name'] ?? '—' }}</td>
                    <td style="font-size: 8.5pt; line-height: 1.35;">
                      @if(!empty($source['salary_display']))
                        <div>{{ $source['salary_display'] }}</div>
                      @else
                        <div>—</div>
                      @endif
                      @if(isset($source['derived_hourly_rate']) && $source['derived_hourly_rate'] !== null)
                        <div class="mono" style="margin-top: 0.5mm;">Расчётная ставка: {{ number_format((float)$source['derived_hourly_rate'], 2, ',', ' ') }} руб./ч</div>
                      @elseif(isset($source['rate']))
                        <div class="mono" style="margin-top: 0.5mm;">Использовано в расчёте: {{ number_format((float)$source['rate'], 2, ',', ' ') }} руб./ч</div>
                      @endif
                    </td>
                    <td style="font-size: 8.3pt; line-height: 1.35;">
                      @if(!empty($source['date']))
                        <div>{{ \Carbon\Carbon::parse($source['date'])->format('d.m.Y') }}</div>
                      @else
                        <div>—</div>
                      @endif
                      <div style="margin-top: 0.5mm;">Скриншот:
                        <strong>{{ !empty($source['has_screenshot']) ? 'Есть' : 'Нет' }}</strong>
                      </div>
                      @if(!empty($source['captured_via']))
                        <div>Источник: {{ $source['captured_via'] === 'chrome' ? 'Chrome capture' : $source['captured_via'] }}</div>
                      @endif
                      @if(isset($source['confidence']) && $source['confidence'] !== null)
                        <div>Confidence: {{ number_format((float)$source['confidence'], 2, ',', ' ') }}</div>
                      @endif
                    </td>
                  </tr>
                  @php $sourceIndex++; @endphp
                @endforeach
              </tbody>
            </table>

            @if(!empty($justification['source_links']))
              <div style="margin-top: 2mm; font-size: 8.6pt; color: #666;">
                <strong>Ссылки на источники:</strong>
                @php $linkIndex = 1; @endphp
                @foreach($justification['source_links'] as $link)
                  @php $sourceLink = $compactReportUrl($link); @endphp
                  <div>{{ $linkIndex }}) <a href="{{ $sourceLink['href'] }}" style="text-decoration: underline; overflow-wrap: anywhere;">{{ $sourceLink['label'] }}</a></div>
                  @php $linkIndex++; @endphp
                @endforeach
              </div>

              <div class="detail-block" style="margin-top: 2mm;">
                В рамках настоящего расчёта определяется рыночная стоимость подрядных работ специалиста: базовая ставка оплаты труда из открытых источников скорректирована на страховые начисления работодателя, фактическую загрузку и плановую рентабельность подрядчика.
              </div>
            @endif
          </div>
          @endif

        @if(!empty($justification['works']))
          <div class="card">
            <div class="card-title">Работы, рассчитанные по данной ставке</div>

            <table style="width: 100%; margin-top: 1mm; font-size: 9pt;">
              <thead>
                <tr>
                  <th style="width: 55%;">Наименование работы</th>
                  <th style="width: 15%; text-align: right;">Часы</th>
                  <th style="width: 15%; text-align: right;">Ставка, руб./ч</th>
                  <th style="width: 15%; text-align: right;">Сумма, руб.</th>
                </tr>
              </thead>
              <tbody>
                @foreach($justification['works'] as $work)
                  <tr>
                    <td style="max-width: 200px;">{{ $work['title'] ?? '—' }}</td>
                    <td class="text-right mono">{{ number_format((float)($work['hours'] ?? 0), 2, ',', ' ') }}</td>
                    <td class="text-right mono">
                      @if(isset($work['rate']))
                        {{ number_format((float)$work['rate'], 2, ',', ' ') }}
                      @else
                        —
                      @endif
                    </td>
                    <td class="text-right mono bold">
                      @if(isset($work['cost']))
                        {{ number_format((float)$work['cost'], 2, ',', ' ') }}
                      @else
                        —
                      @endif
                    </td>
                  </tr>
                @endforeach
                <tr style="background: #efefef;">
                  <td colspan="3" class="text-right" style="font-weight: 800;">Итого:</td>
                  <td class="text-right mono bold">{{ number_format((float)($justification['total_cost'] ?? 0), 2, ',', ' ') }}</td>
                </tr>
              </tbody>
            </table>
          </div>
        @endif

      @endforeach
    @endif

    <!-- === КОТИРОВКИ ФАСАДОВ (ПЕРЕНЕСЕНО В КОНЕЦ ОТЧЕТА) === -->
    @if(!empty($aggregatedGroups))
      <div class="page-break"></div>
      <div class="section-title keep-with-next">Котировки фасадов по группам позиций</div>
      <div style="font-size: 9pt; color: #606060; margin-bottom: 3mm;">
        Детализация ценовых источников для групп позиций с одинаковым набором котировок и методом агрегации.
      </div>
      @foreach($aggregatedGroups as $aggGroup)
        <div style="font-size: 9pt; font-weight: 500; margin-top: 2mm; margin-bottom: 1mm;">
          @php
            $mLabel = match($aggGroup['price_method']) {
                'mean' => 'Среднее',
                'median' => 'Медиана',
                'trimmed_mean' => 'Усеч. среднее',
                default => $aggGroup['price_method'],
            };
          @endphp
          {{ $mLabel }} из {{ $aggGroup['price_sources_count'] ?? count($aggGroup['quotes']) }} источников
          → {{ number_format($aggGroup['price_per_m2'] ?? 0, 2, ',', ' ') }} руб./м²
          @if(!empty($aggGroup['price_min']) && !empty($aggGroup['price_max']))
            ({{ number_format($aggGroup['price_min'], 2, ',', ' ') }} – {{ number_format($aggGroup['price_max'], 2, ',', ' ') }})
          @endif
        </div>
        <table style="font-size: 8.6pt; line-height: 1.05;">
          <thead>
            <tr>
              <th style="width: 20%;">Поставщик</th>
              <th style="width: 18%;">Прайс-лист</th>
              <th class="text-right" style="width: 12%;">Цена/м²</th>
              <th style="width: 12%;">Тип</th>
              <th style="width: 16%;">Файл / URL</th>
              <th style="width: 10%;">Дата</th>
              <th style="width: 12%;">SHA-256</th>
            </tr>
          </thead>
          <tbody>
            @foreach($aggGroup['quotes'] as $q)
              <tr>
                <td>{{ $q['supplier_name'] ?? '—' }}</td>
                <td>{{ $q['price_list_name'] ?? '—' }} (v{{ $q['version_number'] ?? '?' }})</td>
                <td class="text-right mono">{{ number_format($q['price_per_m2'] ?? 0, 2, ',', ' ') }}</td>
                <td>
                  @php
                    $stLabel = match($q['source_type'] ?? '') {
                        'file' => 'Файл',
                        'url' => 'URL',
                        'manual' => 'Ручной',
                        default => '—',
                    };
                  @endphp
                  {{ $stLabel }}
                </td>
                <td style="max-width: 120px; word-break: break-all; font-size: 8pt;">
                  @if(!empty($q['source_url']))
                    @php $sourceLink = $compactReportUrl($q['source_url']); @endphp
                    <a href="{{ $sourceLink['href'] }}">{{ $sourceLink['label'] }}</a>
                  @elseif(!empty($q['original_filename']))
                    @if(!empty($q['price_list_version_id']) && ($q['source_type'] ?? '') === 'file' && !empty($documentToken))
                      <a href="{{ $publicVerifyBaseUrl . '/public/price-file/' . $q['price_list_version_id'] . '/' . $documentToken }}">{{ $q['original_filename'] }}</a>
                    @else
                      {{ $q['original_filename'] }}
                    @endif
                  @else
                    —
                  @endif
                </td>
                <td style="font-size: 8pt;">{{ $q['effective_date'] ?? ($q['captured_at'] ?? '—') }}</td>
                <td class="mono" style="font-size: 7pt; word-break: break-all;">
                  @if(!empty($q['sha256']))
                    {{ substr($q['sha256'], 0, 16) }}…
                  @else
                    —
                  @endif
                </td>
              </tr>
              @if(!empty($q['supplier_article']) || !empty($q['supplier_category']))
              <tr>
                <td colspan="7" style="font-size: 7.5pt; color: #808080; padding-top: 0; padding-bottom: 2px;">
                  @if(!empty($q['supplier_article']))
                    Артикул: {{ $q['supplier_article'] }}
                  @endif
                  @if(!empty($q['supplier_category']))
                    @if(!empty($q['supplier_article'])) · @endif
                    Категория: {{ $q['supplier_category'] }}
                  @endif
                  @if(!empty($q['supplier_description']))
                    @if(!empty($q['supplier_article']) || !empty($q['supplier_category'])) · @endif
                    {{ \Illuminate\Support\Str::limit($q['supplier_description'], 80) }}
                  @endif
                </td>
              </tr>
              @endif
            @endforeach
          </tbody>
        </table>
      @endforeach
    @endif

    <!-- === СПРАВОЧНЫЕ БЛОКИ === -->
    @if(!empty($report['project']['text_blocks']) && is_array($report['project']['text_blocks']))
      <div class="page-break"></div>
      <div class="section-title">Справочные сведения</div>

      @foreach($report['project']['text_blocks'] as $block)
        @if($block && (is_array($block) ? (!empty($block['title']) || !empty($block['text'])) && (($block['enabled'] ?? true) !== false) : trim($block) !== ''))
          <div class="card">
            @if(is_array($block) && isset($block['title']))
              @if(!empty($block['title']))
                <div class="card-title">{{ $block['title'] }}</div>
              @endif
              @if(!empty($block['text']))
                @php
                  $blockHtml = trim((string) $block['text']);
                  $blockHtml = preg_replace('/<p>\s*<\/p>/iu', '', $blockHtml) ?? $blockHtml;
                  $blockHtml = strip_tags($blockHtml, '<p><br><ul><ol><li><strong><em><u><blockquote><h3><h4>');
                @endphp
                <div class="card-body rich-text">{!! $blockHtml !!}</div>
              @endif
            @else
              <div class="card-body">{{ trim($block) }}</div>
            @endif
          </div>
        @endif
      @endforeach
    @endif

    <!-- === ОПИСАНИЯ КОЭФФИЦИЕНТОВ ОТХОДОВ === -->
    @if(!empty($report['project']['waste_plate_description']) && ($report['project']['show_waste_plate_description'] ?? false) === true)
      <div class="card">
        @if(!empty($report['project']['waste_plate_description']['title']))
          <div class="card-title">{{ $report['project']['waste_plate_description']['title'] }}</div>
        @endif
        @if(!empty($report['project']['waste_plate_description']['text']))
          <div class="card-body">{{ trim($report['project']['waste_plate_description']['text']) }}</div>
        @endif
      </div>
    @endif

    @if(!empty($report['project']['waste_edge_description']) && ($report['project']['show_waste_edge_description'] ?? false) === true)
      <div class="card">
        @if(!empty($report['project']['waste_edge_description']['title']))
          <div class="card-title">{{ $report['project']['waste_edge_description']['title'] }}</div>
        @endif
        @if(!empty($report['project']['waste_edge_description']['text']))
          <div class="card-body">{{ trim($report['project']['waste_edge_description']['text']) }}</div>
        @endif
      </div>
    @endif

    @if(!empty($report['project']['waste_operations_description']) && ($report['project']['show_waste_operations_description'] ?? false) === true)
      <div class="card">
        @if(!empty($report['project']['waste_operations_description']['title']))
          <div class="card-title">{{ $report['project']['waste_operations_description']['title'] }}</div>
        @endif
        @if(!empty($report['project']['waste_operations_description']['text']))
          <div class="card-body">{{ trim($report['project']['waste_operations_description']['text']) }}</div>
        @endif
      </div>
    @endif

    <!-- === ПОДПИСЬ === -->
    <div class="signatures">
      <div class="col">
        <div class="muted">Подпись:</div>
        <div class="sign-line">{{ $report['project']['expert_name'] ?? '—' }}</div>
      </div>
      <div class="col">
        <div class="muted">Дата:</div>
        <div class="sign-line">{{ date('d.m.Y') }}</div>
      </div>
    </div>

  </div>
</body>
</html>
