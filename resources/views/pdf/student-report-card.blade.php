<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Report Card - {{ $user['surname'] ?? '' }} {{ $user['firstname'] ?? '' }}</title>
    @php
        $templateKey = $template_key ?? 'classic_academic';
        $isModern = $templateKey === 'modern_scholar';
        $isPremium = $templateKey === 'premium_letterhead';
        $customLayout = $display_options['custom_report_layout'] ?? ['enabled' => false, 'blocks' => []];
        $isCustom = $templateKey === 'custom_builder' && ($customLayout['enabled'] ?? true) !== false;

        $primary = $primary_color ?? '#0f3d7a';
        $secondary = $secondary_color ?? '#c9a84c';
        $bg = $background_color ?? '#ffffff';
        $headerText = $header_text_color ?? '#ffffff';
        $secondaryTint = $secondary_tint_bg ?? '#f8fafc';
        $softBorder = $primary_soft_border ?? '#93c5fd';
        $fontFamily = $font_family ?? 'Arial';

        $opts = array_merge([
            'show_position' => true,
            'show_grade' => true,
            'show_remarks' => true,
            'show_attendance' => true,
            'show_domains' => true,
            'show_qr_code' => true,
            'show_signature' => true,
            'show_student_photo' => true,
            'show_watermark' => true,
        ], $display_options ?? []);

        $cols = array_merge([
            'show_position' => true,
            'show_grade' => true,
            'show_remarks' => true,
            'show_first_term' => false,
            'show_second_term' => false,
            'show_cumulative_total' => false,
            'show_cumulative_average' => false,
        ], $active_columns ?? []);

        $rawPos = trim((string) ($average['position'] ?? ''));
        $hasPos = $rawPos !== '' && !in_array(strtolower($rawPos), ['n/a', '-', '0', 'null', 'recorded'], true);
        $showPosition = !empty($opts['show_position']) && !empty($cols['show_position']) && $hasPos;
        $showGrade = !empty($opts['show_grade']) && !empty($cols['show_grade']);
        $showRemarks = !empty($opts['show_remarks']) && !empty($cols['show_remarks']);

        $isEmptyVal = function ($val): bool {
            if ($val === null) return true;
            $s = trim((string) $val);
            return $s === '' || $s === '0' || strtolower($s) === 'n/a' || $s === '-' || strtolower($s) === 'null';
        };

        $getVal = function ($val, $fallback = 'N/A') use ($isEmptyVal) {
            return $isEmptyVal($val) ? $fallback : $val;
        };

        $hideGradeCol = collect($term_result ?? [])->every(fn ($s) => $isEmptyVal($s['grade'] ?? null));
        $hideRemarkCol = collect($term_result ?? [])->every(fn ($s) => $isEmptyVal($s['remark'] ?? null));

        $maxCa = max(1, (int) ($max_ca_columns ?? 1));
        $caWeight = (int) ($ca_column_value ?? round(40 / $maxCa));

        // Carry-over / cumulative columns
        $showFirstTermCol = !empty($cols['show_first_term']);
        $showSecondTermCol = !empty($cols['show_second_term']);
        $showCumTotalCol = !empty($cols['show_cumulative_total']);
        $showCumAvgCol = !empty($cols['show_cumulative_average']);

        // Build Student Bio Items (matching ShowResult.tsx lines 919-943)
        $fullName = trim(($user['surname'] ?? '') . ' ' . ($user['firstname'] ?? '') . ' ' . ($user['third_name'] ?? ''));
        $resumptionFormatted = !empty($average['resumption_date'])
            ? date('d/m/Y', strtotime((string) $average['resumption_date']))
            : 'N/A';

        $bioItems = [
            ['Name', $fullName ?: 'N/A'],
            ['Admission No', $getVal($user['reg_no'] ?? null)],
            ['Class', $getVal($class_name ?? null)],
            ['Session', $getVal($session ?? null)],
            ['Gender', $getVal($user['sex'] ?? null)],
            ['DOB', $getVal($user['dob'] ?? null)],
            ['Term', $getVal($term ?? null)],
            ['Class Size', $getVal($average['class_size'] ?? null)],
        ];
        if ($showPosition) {
            $bioItems[] = ['Position', $getVal($average['position'] ?? null)];
        }
        if (!empty($opts['show_attendance'])) {
            $bioItems[] = ['Present', $getVal($average['no_present'] ?? null) . ' Days'];
            $bioItems[] = ['Times Open', $getVal($average['school_open'] ?? null) . ' Days'];
        }
        $bioItems[] = ['Resumption Date', $resumptionFormatted];

        $bioPairs = array_chunk($bioItems, 2);
    @endphp
    <style>
        @page {
            margin: 8mm 8mm 8mm 8mm;
            size: A4 portrait;
        }
        body {
            font-family: {{ $fontFamily }}, Helvetica, Arial, sans-serif;
            color: #111827;
            background-color: #ffffff;
            margin: 0;
            padding: 0;
            font-size: 10px;
            line-height: 1.3;
        }
        table {
            width: 100%;
            border-collapse: collapse;
        }
        .report-sheet {
            background-color: {{ $bg }};
            border: 3px solid {{ $primary }};
            @if($isModern)
                border-radius: 16px;
            @else
                border-radius: 8px;
            @endif
            @if($isPremium)
                border-top: 10px solid {{ $primary }};
            @endif
            padding: 12px 14px;
            position: relative;
        }
        .watermark-wrap {
            position: absolute;
            top: 28%;
            left: 20%;
            width: 60%;
            text-align: center;
            opacity: 0.05;
            z-index: 0;
        }
        .watermark-wrap img {
            width: 260px;
            height: 260px;
            object-fit: contain;
        }
        .sheet-inner {
            position: relative;
            z-index: 1;
        }
        .header-table {
            border-bottom: 2px solid {{ $primary }};
            padding-bottom: 8px;
            margin-bottom: 8px;
        }
        .logo-box {
            width: 76px;
            height: 76px;
            border-radius: 6px;
            border: 2px solid {{ $secondary }};
            object-fit: cover;
        }
        .photo-box {
            width: 76px;
            height: 76px;
            border-radius: 6px;
            border: 2px solid {{ $secondary }};
            object-fit: cover;
        }
        .photo-placeholder {
            width: 76px;
            height: 76px;
            border: 2px dashed {{ $primary }};
            border-radius: 6px;
            text-align: center;
            font-size: 9.5px;
            color: #666666;
            line-height: 74px;
        }
        .school-title {
            margin: 0;
            font-size: 18px;
            font-weight: bold;
            color: {{ $primary }};
            @if($isPremium)
                font-family: Georgia, 'Times New Roman', serif;
                letter-spacing: 0.5px;
            @endif
        }
        .school-sub {
            margin: 2px 0;
            font-size: 10px;
            color: #374151;
        }
        .report-banner {
            margin-top: 5px;
            font-size: 13px;
            font-weight: bold;
            text-transform: uppercase;
            background-color: {{ $primary }};
            color: {{ $headerText }};
            padding: 5px 10px;
            border-radius: 6px;
            text-align: center;
            letter-spacing: 1px;
            border: 1px solid {{ $secondary }};
        }
        .bio-pill {
            border: 1px solid {{ $softBorder }};
            border-left: 4px solid {{ $primary }};
            border-radius: 7px;
            padding: 4px 7px;
            font-size: 9.5px;
            background-color: {{ $secondaryTint }};
            color: #111827;
        }
        .bio-pill strong {
            color: {{ $primary }};
        }
        .scores-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 9.5px;
            margin-top: 6px;
        }
        .scores-table th {
            border: 1px solid {{ $primary }};
            padding: 5px 4px;
            text-align: center;
            background-color: {{ $primary }};
            color: {{ $headerText }};
            font-weight: bold;
        }
        .scores-table td {
            border: 1px solid {{ $softBorder }};
            padding: 4px 4px;
            text-align: center;
            color: #111827;
        }
        .scores-table tr.even-row td {
            background-color: #f8fafc;
        }
        .summary-chip {
            display: inline-block;
            background-color: {{ $secondary }};
            border: 1px solid {{ $primary }};
            border-radius: 14px;
            padding: 3px 8px;
            font-size: 9.5px;
            font-weight: bold;
            color: #111827;
            margin-right: 6px;
        }
        .analytics-card {
            border: 1px solid {{ $primary }};
            border-radius: 8px;
            padding: 6px 8px;
            background-color: #ffffff;
        }
        .analytics-heading {
            margin: 0 0 5px 0;
            color: {{ $primary }};
            font-size: 10px;
            font-weight: bold;
            text-transform: uppercase;
            border-left: 4px solid {{ $primary }};
            padding-left: 6px;
        }
        .bar-track {
            height: 7px;
            border-radius: 4px;
            background-color: #e2e8f0;
            width: 100%;
            overflow: hidden;
        }
        .bar-fill {
            height: 7px;
            border-radius: 4px;
        }
        .domain-table {
            width: 100%;
            border-collapse: collapse;
            border: 1px solid {{ $primary }};
            font-size: 9.5px;
            background-color: #ffffff;
        }
        .domain-title {
            font-weight: bold;
            color: {{ $primary }};
            padding: 4px;
            border-bottom: 2px solid {{ $primary }};
            text-align: center;
            font-size: 10px;
        }
        .domain-table td {
            border: 1px solid {{ $softBorder }};
            padding: 3.5px 5px;
            text-align: center;
        }
        .remarks-box {
            margin-top: 8px;
            border: 1px solid {{ $softBorder }};
            border-radius: 9px;
            padding: 7px 9px;
            background-color: #ffffff;
            font-size: 9.5px;
            line-height: 1.45;
        }
        .sig-footer {
            margin-top: 10px;
            @if($isPremium)
                border-top: 1px solid {{ $softBorder }};
                padding-top: 8px;
            @endif
        }
    </style>
</head>
<body>
<div class="report-sheet">
    @if(!empty($opts['show_watermark']) && !empty($school_info['logo']))
        <div class="watermark-wrap">
            <img src="{{ $school_info['logo'] }}" alt="Watermark" />
        </div>
    @endif

    <div class="sheet-inner">
        <!-- HEADER -->
        <table class="header-table">
            <tr>
                <td style="width: 84px; vertical-align: middle; text-align: left;">
                    @if(!empty($school_info['logo']))
                        <img src="{{ $school_info['logo'] }}" class="logo-box" width="76" height="76" alt="School Logo" />
                    @else
                        <div class="photo-placeholder" style="border-style: solid; border-color: {{ $secondary }}; background: {{ $secondaryTint }}; font-weight: bold; color: {{ $primary }};">
                            LOGO
                        </div>
                    @endif
                </td>
                <td style="vertical-align: middle; text-align: center; padding: 0 8px;">
                    <h1 class="school-title">{{ $school_info['name'] ?? 'School Name' }}</h1>
                    @if(!empty($school_info['address']))
                        <p class="school-sub">{{ $school_info['address'] }}</p>
                    @endif
                    @if(!empty($school_info['phone']))
                        <p class="school-sub">Tel: {{ $school_info['phone'] }}</p>
                    @endif
                    <div class="report-banner">
                        {{ strtoupper((string) ($term ?? 'TERM')) }} REPORT SHEET
                    </div>
                </td>
                @if(!empty($opts['show_student_photo']))
                    <td style="width: 84px; vertical-align: middle; text-align: right;">
                        @if(!empty($user_photo_base64))
                            <img src="{{ $user_photo_base64 }}" class="photo-box" width="76" height="76" alt="Student Photo" />
                        @else
                            <div class="photo-placeholder">Student Photo</div>
                        @endif
                    </td>
                @endif
            </tr>
        </table>

        {{-- 1. STUDENT INFO BLOCK --}}
        @php ob_start(); @endphp
        <table style="margin-top: 4px; margin-bottom: 4px;">
            @foreach($bioPairs as $pair)
                <tr>
                    <td style="width: 50%; padding: 2.5px 4px 2.5px 0; vertical-align: top;">
                        <div class="bio-pill">
                            <strong>{{ $pair[0][0] }}:</strong> {{ $pair[0][1] }}
                        </div>
                    </td>
                    <td style="width: 50%; padding: 2.5px 0 2.5px 4px; vertical-align: top;">
                        @if(isset($pair[1]))
                            <div class="bio-pill">
                                <strong>{{ $pair[1][0] }}:</strong> {{ $pair[1][1] }}
                            </div>
                        @endif
                    </td>
                </tr>
            @endforeach
        </table>
        @php $studentInfoHtml = ob_get_clean(); @endphp

        {{-- 2. SCORES TABLE + SUMMARY CHIPS BLOCK --}}
        @php ob_start(); @endphp
        <table class="scores-table">
            <thead>
                <tr>
                    <th style="text-align: left; padding-left: 6px;">Subject</th>
                    @for($i = 0; $i < $maxCa; $i++)
                        <th>CA ({{ $caWeight }})</th>
                    @endfor
                    <th>Exam (60)</th>
                    <th>Total</th>
                    @if($showFirstTermCol)
                        <th>First Term</th>
                    @endif
                    @if($showSecondTermCol)
                        <th>Second Term</th>
                    @endif
                    @if($showCumTotalCol)
                        <th>Cum Total</th>
                    @endif
                    @if($showCumAvgCol)
                        <th>Cum Avg</th>
                    @endif
                    @if($showGrade && !$hideGradeCol)
                        <th>Grade</th>
                    @endif
                    @if($showRemarks && !$hideRemarkCol)
                        <th>Remark</th>
                    @endif
                </tr>
            </thead>
            <tbody>
                @forelse($term_result as $idx => $subject)
                    @php
                        $caArr = $subject['ca_array'] ?? [];
                        $carry = is_array($subject['carry_over'] ?? null) ? $subject['carry_over'] : [];
                        $carryTerms = is_array($carry['terms'] ?? null) ? $carry['terms'] : [];
                        $firstTermScore = $carryTerms['First Term'] ?? ($subject['firstterm'] ?? '');
                        $secondTermScore = $carryTerms['Second Term'] ?? ($subject['secondterm'] ?? '');
                        $cumTotScore = $subject['cumulative_total'] ?? ($carry['cumulative_total'] ?? '');
                        $cumAvgScore = $subject['cumulative_average'] ?? ($carry['cumulative_average'] ?? ($subject['average'] ?? ''));
                    @endphp
                    <tr class="{{ $idx % 2 === 0 ? 'even-row' : '' }}">
                        <td style="text-align: left; padding-left: 6px; font-weight: 600;">
                            {{ $subject['subject_name'] ?? 'Subject' }}
                        </td>
                        @for($c = 0; $c < $maxCa; $c++)
                            <td>{{ isset($caArr[$c]) ? $caArr[$c] : '' }}</td>
                        @endfor
                        <td>{{ $subject['exam_val'] ?? '' }}</td>
                        <td style="font-weight: bold;">{{ $subject['total_val'] ?? '' }}</td>
                        @if($showFirstTermCol)
                            <td>{{ !$isEmptyVal($firstTermScore) ? $firstTermScore : '' }}</td>
                        @endif
                        @if($showSecondTermCol)
                            <td>{{ !$isEmptyVal($secondTermScore) ? $secondTermScore : '' }}</td>
                        @endif
                        @if($showCumTotalCol)
                            <td>{{ !$isEmptyVal($cumTotScore) ? $cumTotScore : '' }}</td>
                        @endif
                        @if($showCumAvgCol)
                            <td>{{ !$isEmptyVal($cumAvgScore) ? $cumAvgScore : '' }}</td>
                        @endif
                        @if($showGrade && !$hideGradeCol)
                            <td style="font-weight: bold;">{{ $subject['grade'] ?? '' }}</td>
                        @endif
                        @if($showRemarks && !$hideRemarkCol)
                            <td>{{ $subject['remark'] ?? '' }}</td>
                        @endif
                    </tr>
                @empty
                    <tr>
                        <td colspan="{{ 4 + $maxCa }}" style="padding: 10px; color: #6b7280;">No subject scores recorded.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>

        <div style="margin-top: 7px; {{ $isPremium ? 'text-align: center;' : '' }}">
            <span class="summary-chip">
                Average: {{ $getVal($average['total_average'] ?? null) }}%
            </span>
            @if($showGrade)
                <span class="summary-chip">
                    Grade: {{ $getVal($average['total_grade'] ?? null) }}
                </span>
            @endif
            <span class="summary-chip">
                Status: {{ $getVal($average['general_remark'] ?? null) }}
            </span>
        </div>
        @php $scoresTableHtml = ob_get_clean(); @endphp

        {{-- 3. PERFORMANCE CHART & RESULT ANALYTICS BLOCK --}}
        @php ob_start(); @endphp
        @if(!empty($opts['show_domains']))
            @if($isModern)
                {{-- Stacked for Modern Scholar right sidebar --}}
                <div class="analytics-card" style="margin-top: 6px;">
                    <div class="analytics-heading">Subject Performance</div>
                    <table>
                        @foreach($top_performance_rows ?? [] as $pRow)
                            <tr>
                                <td style="width: 44%; font-size: 8.5px; padding: 2px 3px 2px 0; white-space: nowrap; overflow: hidden;">
                                    {{ \Illuminate\Support\Str::limit($pRow['name'], 18) }}
                                </td>
                                <td style="width: 42%; padding: 2px 4px; vertical-align: middle;">
                                    <div class="bar-track">
                                        <div class="bar-fill" style="width: {{ $pRow['total'] }}%; background-color: {{ $pRow['color'] }};"></div>
                                    </div>
                                </td>
                                <td style="width: 14%; font-size: 8.5px; font-weight: bold; text-align: right; padding: 2px 0;">
                                    {{ $pRow['total'] }}%
                                </td>
                            </tr>
                        @endforeach
                    </table>
                </div>
                <div class="analytics-card" style="margin-top: 6px;">
                    <div class="analytics-heading">Result Analytics</div>
                    <table>
                        @foreach($analytics_rows ?? [] as $aRow)
                            <tr>
                                <td style="width: 42%; font-size: 8.5px; padding: 2px 3px 2px 0;">{{ $aRow['label'] }}</td>
                                <td style="width: 42%; padding: 2px 4px; vertical-align: middle;">
                                    <div class="bar-track">
                                        <div class="bar-fill" style="width: {{ $aRow['percent'] }}%; background-color: {{ $aRow['color'] }};"></div>
                                    </div>
                                </td>
                                <td style="width: 16%; font-size: 8.5px; font-weight: bold; text-align: right; padding: 2px 0;">
                                    {{ $aRow['value'] }}
                                </td>
                            </tr>
                        @endforeach
                    </table>
                </div>
            @else
                {{-- 2-Column Side-by-Side for Classic, Premium, Custom --}}
                <table style="margin-top: 8px;">
                    <tr>
                        <td style="width: 56%; padding-right: 5px; vertical-align: top;">
                            <div class="analytics-card">
                                <div class="analytics-heading">Subject Performance</div>
                                <table>
                                    @foreach($top_performance_rows ?? [] as $pRow)
                                        <tr>
                                            <td style="width: 38%; font-size: 9px; padding: 2.5px 4px 2.5px 0;">
                                                {{ \Illuminate\Support\Str::limit($pRow['name'], 22) }}
                                            </td>
                                            <td style="width: 48%; padding: 2.5px 4px; vertical-align: middle;">
                                                <div class="bar-track">
                                                    <div class="bar-fill" style="width: {{ $pRow['total'] }}%; background-color: {{ $pRow['color'] }};"></div>
                                                </div>
                                            </td>
                                            <td style="width: 14%; font-size: 9px; font-weight: bold; text-align: right; padding: 2.5px 0;">
                                                {{ $pRow['total'] }}%
                                            </td>
                                        </tr>
                                    @endforeach
                                </table>
                            </div>
                        </td>
                        <td style="width: 44%; padding-left: 5px; vertical-align: top;">
                            <div class="analytics-card">
                                <div class="analytics-heading">Result Analytics</div>
                                <table>
                                    @foreach($analytics_rows ?? [] as $aRow)
                                        <tr>
                                            <td style="width: 38%; font-size: 9px; padding: 2.5px 4px 2.5px 0;">{{ $aRow['label'] }}</td>
                                            <td style="width: 46%; padding: 2.5px 4px; vertical-align: middle;">
                                                <div class="bar-track">
                                                    <div class="bar-fill" style="width: {{ $aRow['percent'] }}%; background-color: {{ $aRow['color'] }};"></div>
                                                </div>
                                            </td>
                                            <td style="width: 16%; font-size: 9px; font-weight: bold; text-align: right; padding: 2.5px 0;">
                                                {{ $aRow['value'] }}
                                            </td>
                                        </tr>
                                    @endforeach
                                </table>
                            </div>
                        </td>
                    </tr>
                </table>
            @endif
        @endif
        @php $performanceChartHtml = ob_get_clean(); @endphp

        {{-- 4. AFFECTIVE & PSYCHOMOTOR DOMAINS BLOCK --}}
        @php ob_start(); @endphp
        @if(!empty($opts['show_domains']) && (!empty($affective_domains) || !empty($psychomotor_domains)))
            @if($isModern)
                @if(!empty($affective_domains))
                    <div style="margin-top: 6px;">
                        <div class="domain-title">Affective Domain</div>
                        <table class="domain-table">
                            <tbody>
                                @foreach($affective_domains as $dom)
                                    <tr>
                                        <td>{{ $dom['domain'] ?? '' }}</td>
                                        <td>{{ $dom['rating'] ?? '' }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
                @if(!empty($psychomotor_domains))
                    <div style="margin-top: 6px;">
                        <div class="domain-title">Psychomotor Skills</div>
                        <table class="domain-table">
                            <tbody>
                                @foreach($psychomotor_domains as $dom)
                                    <tr>
                                        <td>{{ $dom['domain'] ?? '' }}</td>
                                        <td>{{ $dom['rating'] ?? '' }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            @else
                <table style="margin-top: 8px;">
                    <tr>
                        @if(!empty($affective_domains))
                            <td style="width: {{ !empty($psychomotor_domains) ? '50%' : '100%' }}; {{ !empty($psychomotor_domains) ? 'padding-right: 5px;' : '' }} vertical-align: top;">
                                <div class="domain-title">Affective Domain</div>
                                <table class="domain-table">
                                    <tbody>
                                        @foreach($affective_domains as $dom)
                                            <tr>
                                                <td>{{ $dom['domain'] ?? '' }}</td>
                                                <td>{{ $dom['rating'] ?? '' }}</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </td>
                        @endif
                        @if(!empty($psychomotor_domains))
                            <td style="width: {{ !empty($affective_domains) ? '50%' : '100%' }}; {{ !empty($affective_domains) ? 'padding-left: 5px;' : '' }} vertical-align: top;">
                                <div class="domain-title">Psychomotor Skills</div>
                                <table class="domain-table">
                                    <tbody>
                                        @foreach($psychomotor_domains as $dom)
                                            <tr>
                                                <td>{{ $dom['domain'] ?? '' }}</td>
                                                <td>{{ $dom['rating'] ?? '' }}</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </td>
                        @endif
                    </tr>
                </table>
            @endif
        @endif
        @php $domainsHtml = ob_get_clean(); @endphp

        {{-- 5. COMMENTS & REMARKS BLOCK --}}
        @php ob_start(); @endphp
        @if(!empty($opts['show_remarks']))
            <div class="remarks-box">
                <p style="margin: 0 0 4px 0;">
                    <strong style="color: {{ $primary }};">Teacher's Remark:</strong>
                    {{ $getVal($average['class_teacher_comment'] ?? null, '') }}
                </p>
                <p style="margin: 0;">
                    <strong style="color: {{ $primary }};">Principal/HM Remark:</strong>
                    {{ $getVal($average['principal_comment'] ?? null, '') }}
                </p>
            </div>
        @endif
        @php $commentsHtml = ob_get_clean(); @endphp

        {{-- 6. SIGNATURE & QR CODE BLOCK --}}
        @php ob_start(); @endphp
        <table class="sig-footer">
            <tr>
                <td style="width: 60%; vertical-align: bottom; text-align: left;">
                    @if(!empty($opts['show_signature']) && (!empty($school_info['principal_signature']) || !empty($school_info['stamp'])))
                        <table>
                            <tr>
                                @if(!empty($school_info['principal_signature']))
                                    <td style="width: 140px; text-align: center; vertical-align: bottom;">
                                        <img src="{{ $school_info['principal_signature'] }}" width="110" height="48" alt="Signature" style="width: 110px; height: 48px; object-fit: contain;" />
                                        <div style="color: {{ $primary }}; font-weight: bold; font-size: 9.5px; margin-top: 2px;">
                                            Principal/HM Signature
                                        </div>
                                    </td>
                                @endif
                                @if(!empty($school_info['stamp']))
                                    <td style="text-align: left; vertical-align: bottom; padding-left: 10px;">
                                        <img src="{{ $school_info['stamp'] }}" width="58" height="58" alt="Stamp" style="width: 58px; height: 58px; object-fit: contain;" />
                                    </td>
                                @endif
                            </tr>
                        </table>
                    @endif
                </td>
                <td style="width: 40%; vertical-align: bottom; text-align: right;">
                    @if(!empty($opts['show_qr_code']) && !empty($qr_code_base64))
                        <div style="display: inline-block; text-align: center;">
                            <img src="{{ $qr_code_base64 }}" width="72" height="72" alt="Verify QR" style="width: 72px; height: 72px;" />
                            <div style="color: {{ $primary }}; font-weight: bold; font-size: 9.5px; margin-top: 2px;">
                                Verify Result
                            </div>
                        </div>
                    @endif
                </td>
            </tr>
        </table>
        @php
            $signatureHtml = ob_get_clean();
            $blocksMap = [
                'student_info' => $studentInfoHtml,
                'scores_table' => $scoresTableHtml,
                'performance_chart' => $performanceChartHtml,
                'domains' => $domainsHtml,
                'comments' => $commentsHtml,
                'signature' => $signatureHtml,
            ];
        @endphp

        {{-- RENDER SELECTED SCHOOL TEMPLATE LAYOUT --}}
        @if($isCustom)
            {{-- Custom Builder Layout: Respects block order, visibility, and full/half width --}}
            @php
                $visibleBlocks = collect($customLayout['blocks'] ?? [])
                    ->filter(fn ($b) => is_array($b) && ($b['visible'] ?? true) !== false)
                    ->values()
                    ->all();
                $rowsOfBlocks = [];
                $pendingHalf = null;
                foreach ($visibleBlocks as $blk) {
                    $w = ($blk['width'] ?? 'full') === 'half' ? 'half' : 'full';
                    if ($w === 'half') {
                        if ($pendingHalf === null) {
                            $pendingHalf = $blk;
                        } else {
                            $rowsOfBlocks[] = ['type' => 'pair', 'left' => $pendingHalf, 'right' => $blk];
                            $pendingHalf = null;
                        }
                    } else {
                        if ($pendingHalf !== null) {
                            $rowsOfBlocks[] = ['type' => 'single', 'block' => $pendingHalf];
                            $pendingHalf = null;
                        }
                        $rowsOfBlocks[] = ['type' => 'single', 'block' => $blk];
                    }
                }
                if ($pendingHalf !== null) {
                    $rowsOfBlocks[] = ['type' => 'single', 'block' => $pendingHalf];
                }
            @endphp

            @foreach($rowsOfBlocks as $rItem)
                @if($rItem['type'] === 'single')
                    @php $bType = $rItem['block']['type'] ?? ''; @endphp
                    <div>{!! $blocksMap[$bType] ?? '' !!}</div>
                @else
                    @php
                        $lType = $rItem['left']['type'] ?? '';
                        $rType = $rItem['right']['type'] ?? '';
                    @endphp
                    <table style="margin-top: 6px;">
                        <tr>
                            <td style="width: 50%; padding-right: 5px; vertical-align: top;">
                                {!! $blocksMap[$lType] ?? '' !!}
                            </td>
                            <td style="width: 50%; padding-left: 5px; vertical-align: top;">
                                {!! $blocksMap[$rType] ?? '' !!}
                            </td>
                        </tr>
                    </table>
                @endif
            @endforeach

        @elseif($isModern)
            {{-- Modern Scholar Layout: Full Student Info + 2-Col Body (Scores Left, Insights & Domains Right) --}}
            {!! $studentInfoHtml !!}
            <table style="margin-top: 6px;">
                <tr>
                    <td style="width: 60%; padding-right: 6px; vertical-align: top;">
                        {!! $scoresTableHtml !!}
                    </td>
                    <td style="width: 40%; padding-left: 6px; vertical-align: top;">
                        {!! $performanceChartHtml !!}
                        {!! $domainsHtml !!}
                    </td>
                </tr>
            </table>
            {!! $commentsHtml !!}
            {!! $signatureHtml !!}

        @elseif($isPremium)
            {{-- Premium Letterhead Layout: Top Border Divider, Centered Chips, Side-by-Side Analytics & Domains --}}
            {!! $studentInfoHtml !!}
            <div style="border-top: 1px solid {{ $softBorder }}; margin-top: 8px; padding-top: 4px;">
                {!! $scoresTableHtml !!}
                {!! $performanceChartHtml !!}
                {!! $domainsHtml !!}
            </div>
            {!! $commentsHtml !!}
            {!! $signatureHtml !!}

        @else
            {{-- Classic Academic Layout --}}
            {!! $studentInfoHtml !!}
            {!! $scoresTableHtml !!}
            {!! $performanceChartHtml !!}
            {!! $domainsHtml !!}
            {!! $commentsHtml !!}
            {!! $signatureHtml !!}
        @endif
    </div>
</div>
</body>
</html>
