<?php

namespace App\Services\Education\MonthlyReport;

use App\Models\Branch;
use App\Models\Company;
use App\Models\MrReport;
use App\Models\MrTemplateVersion;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Printable report: one HTML document used for the browser print view and for the A4 PDF (mPDF with Hind Siliguri, OpenType shaping for Bangla).
 * The document is built only from stored data of the chosen version, so a printout always matches what was submitted or corrected.
 */
class ReportDocument
{
    private const MONTHS_BN = ['', 'জানুয়ারি', 'ফেব্রুয়ারি', 'মার্চ', 'এপ্রিল', 'মে', 'জুন', 'জুলাই', 'আগস্ট', 'সেপ্টেম্বর', 'অক্টোবর', 'নভেম্বর', 'ডিসেম্বর'];
    private const MONTHS_EN = ['', 'January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
    private const STATUS_BN = ['draft' => 'খসড়া', 'submitted' => 'জমা দেওয়া হয়েছে', 'under_review' => 'CEO পর্যালোচনায়', 'corrected' => 'CEO সংশোধিত', 'approved' => 'অনুমোদিত', 'archived' => 'আর্কাইভ'];
    private const STATUS_EN = ['draft' => 'Draft', 'submitted' => 'Submitted', 'under_review' => 'Under CEO review', 'corrected' => 'CEO corrected', 'approved' => 'Approved', 'archived' => 'Archived'];

    /** version: current (latest, with CEO corrections) or original (exactly as submitted). */
    public function payload(MrReport $r, string $version): array
    {
        $sub = DB::table('mr_report_submissions')->where('report_id', $r->id)->first();
        if ($version === 'original' && $sub) {
            $data = json_decode($sub->snapshot, true);
            $src = json_decode($sub->sources, true);
            $st = json_decode($sub->structure, true);
        } else {
            $version = 'current';
            $data = $r->data;
            $src = $r->sources;
            $st = $sub ? json_decode($sub->structure, true) : MrTemplateVersion::query()->findOrFail($r->template_version_id)->structure;
        }
        $co = Company::withoutGlobalScopes()->findOrFail($r->company_id);
        $br = Branch::withoutGlobalScopes()->findOrFail($r->branch_id);
        $u = User::query()->whereIn('id', array_filter([$r->prepared_by, $r->responsible_user_id, $r->approved_by]))->pluck('name', 'id');

        return ['report' => $r, 'version' => $version, 'data' => $data, 'sources' => $src, 'structure' => $st, 'company' => $co, 'branch' => $br, 'users' => $u,
            'tv' => (int) DB::table('mr_template_versions')->where('id', $r->template_version_id)->value('version')];
    }

    private function e(?string $s): string
    {
        return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** Light version of a #RRGGBB colour (mPDF does not understand 8-digit alpha colours). */
    private function tint(string $hex, float $mix = 0.88): string
    {
        $h = ltrim($hex, '#');
        $c = array_map(fn ($i) => hexdec(substr($h, $i, 2)), [0, 2, 4]);

        return sprintf('#%02X%02X%02X', ...array_map(fn ($v) => (int) round($v + (255 - $v) * $mix), $c));
    }

    /** A calculated column prints like the number columns it is made of (money stays money). */
    private function colType(array $sec, array $c): string
    {
        if ($c['type'] === 'calculated') {
            $first = collect($sec['columns'])->firstWhere('key', $c['calc']['cols'][0] ?? '');

            return $first['type'] ?? 'integer';
        }

        return $c['type'];
    }

    private function money(int $minor): string
    {
        return number_format($minor / 100, 2);
    }

    private function cell(array $col, mixed $v, string $src): string
    {
        if ($v === null || $v === '') {
            return $src === 'unavailable' ? '—' : '';
        }
        $s = match ($col['type']) {
            'currency' => $this->money((int) $v),
            'percentage' => rtrim(rtrim(number_format((float) $v, 2), '0'), '.').'%',
            'decimal' => rtrim(rtrim(number_format((float) $v, 2), '0'), '.'),
            default => (string) $v,
        };

        return $this->e($s).($src === 'ceo' ? ' <span class="adj">*</span>' : '');
    }

    private function label(array $row, array $sec, string $lang): string
    {
        $lc = collect($sec['columns'])->firstWhere('role', 'label')['key'] ?? null;
        $typed = $lc ? (((array) $row['cells'])[$lc] ?? '') : '';
        if ($typed !== '') {
            return $this->e($typed);
        }

        return $this->e($lang === 'en' ? ($row['label_en'] ?: $row['label_bn']) : ($row['label_bn'] ?: $row['label_en']));
    }

    public function html(array $p, string $lang = 'bn', bool $print = false): string
    {
        $r = $p['report'];
        $bn = $lang !== 'en';
        $t = fn (string $b, string $e) => $bn ? $b : $e;
        $mon = $bn ? self::MONTHS_BN[$r->month] : self::MONTHS_EN[$r->month];
        $status = ($bn ? self::STATUS_BN : self::STATUS_EN)[$r->status] ?? $r->status;
        $tz = fn ($d) => $d ? \Carbon\CarbonImmutable::parse($d)->timezone('Asia/Dhaka')->format('d M Y, h:i A') : '—';
        $out = '<!DOCTYPE html><html lang="'.($bn ? 'bn' : 'en').'"><head><meta charset="utf-8"><title>'.$this->e($r->reference).'</title><style>'.$this->css($print).'</style></head><body>';
        if ($print) {
            $out .= '<div class="noprint bar"><button onclick="window.print()">'.$t('প্রিন্ট করুন', 'Print').'</button></div>';
        }
        $out .= '<div class="head"><h1>'.$t('অফিস মাসিক ম্যানেজমেন্ট রিপোর্ট', 'Office Monthly Management Report').'</h1><div class="co">'.$this->e($bn ? ($p['company']->name_bn ?: $p['company']->name) : $p['company']->name).'</div>'
            .'<div class="addr">'.$this->e($p['branch']->address ?: $p['company']->address).'</div></div>';
        $out .= '<table class="meta"><tr><td><b>'.$t('সেন্টারের নাম', 'Centre').':</b> '.$this->e($bn ? ($p['branch']->name_bn ?: $p['branch']->name) : $p['branch']->name).'</td><td><b>'.$t('মাস', 'Month').':</b> '.$mon.'</td><td><b>'.$t('সাল', 'Year').':</b> '.$r->year.'</td></tr>'
            .'<tr><td><b>'.$t('রিপোর্ট নম্বর', 'Reference').':</b> '.$this->e($r->reference).'</td><td><b>'.$t('অবস্থা', 'Status').':</b> '.$this->e($status).($r->revision ? ' (R'.$r->revision.')' : '').'</td><td><b>'.$t('টেমপ্লেট', 'Template').':</b> v'.$p['tv'].'</td></tr>'
            .'<tr><td><b>'.$t('প্রস্তুতকারী', 'Prepared by').':</b> '.$this->e($p['users'][$r->prepared_by] ?? '—').'</td><td><b>'.$t('দায়িত্বপ্রাপ্ত ম্যানেজার', 'Responsible manager').':</b> '.$this->e($p['users'][$r->responsible_user_id] ?? '—').'</td>'
            .'<td><b>'.$t('জমার সময়', 'Submitted').':</b> '.$tz($r->submitted_at).'</td></tr>'
            .'<tr><td colspan="3"><b>'.$t('CEO অনুমোদন', 'CEO approval').':</b> '.($r->approved_at ? $this->e($p['users'][$r->approved_by] ?? '').' · '.$tz($r->approved_at) : $t('অনুমোদনের অপেক্ষায়', 'Not approved yet')).'</td></tr></table>';
        $notes = $p['sources']['_notes'] ?? [];
        foreach ($p['structure']['sections'] as $i => $sec) {
            $col = $this->e($sec['color']);
            $title = $bn ? ($sec['title_bn'] ?: $sec['title_en']) : ($sec['title_en'] ?: $sec['title_bn']);
            $n = count($sec['columns']) + (empty($sec['serial']) ? 0 : 1);
            $out .= '<div class="sec"><table class="grid"><thead><tr><th colspan="'.$n.'" class="sh" style="background:'.$this->tint($sec['color']).';color:'.$col.';border-left:5px solid '.$col.'">'.($i + 1).'. '.$this->e($title).'</th></tr><tr>';
            if (! empty($sec['serial'])) {
                $out .= '<th class="n ch" style="background:'.$col.';color:#ffffff">#</th>';
            }
            foreach ($sec['columns'] as $c) {
                $out .= '<th class="ch" style="background:'.$col.';color:#ffffff">'.$this->e($bn ? ($c['title_bn'] ?: $c['title_en']) : ($c['title_en'] ?: $c['title_bn'])).'</th>';
            }
            $out .= '</tr></thead><tbody>';
            $rows = $p['data'][$sec['key']]['rows'] ?? [];
            foreach ($rows as $k => $row) {
                $out .= '<tr'.(($row['kind'] ?? null) === 'total' ? ' class="tot"' : '').'>';
                if (! empty($sec['serial'])) {
                    $out .= '<td class="n">'.($k + 1).'</td>';
                }
                foreach ($sec['columns'] as $c) {
                    $v = ((array) $row['cells'])[$c['key']] ?? null;
                    $src = $p['sources'][$sec['key'].'.'.$row['key'].'.'.$c['key']] ?? '';
                    if (($c['role'] ?? null) === 'label') {
                        $out .= '<td>'.($this->label($row, $sec, $lang) ?: '&nbsp;').'</td>';
                    } else {
                        $t2 = $this->colType($sec, $c);
                        $isNum = in_array($t2, ReportTemplates::NUMERIC, true);
                        $txt = $c['type'] === 'long_text' ? nl2br($this->e((string) $v)) : $this->cell(['type' => $t2] + $c, $v, $src);
                        $out .= '<td class="'.($isNum ? 'r' : '').'">'.($txt === '' ? '&nbsp;' : $txt).'</td>';
                    }
                }
                $out .= '</tr>';
            }
            if ($rows === []) {
                $out .= '<tr><td colspan="'.$n.'" class="empty">—</td></tr>';
            }
            $out .= '</tbody></table>';
            if ($sec['key'] === 'totals') {
                $out .= '<div class="note">'.$t('এই অংশের সংখ্যা ম্যানেজমেন্ট-ঘোষিত রিপোর্টিং ফিগার; হিসাব বইয়ের সংশোধন নয়।', 'Management-declared reporting figures; not an accounting entry.').'</div>';
            }
            $out .= '</div>';
        }
        $decl = (array) ($p['structure']['declarations'] ?? []);
        if ($decl !== []) {
            $sub = DB::table('mr_report_submissions')->where('report_id', $p['report']->id)->value('declarations');
            $acc = $sub ? json_decode($sub, true) : [];
            $out .= '<div class="sec" style="page-break-inside:avoid"><table class="grid" style="width:100%"><thead><tr><th colspan="2" style="background:#334155;color:#fff;text-align:left">'.$t('ম্যানেজারের ঘোষণা', 'Manager\'s declaration').'</th></tr></thead><tbody>';
            foreach ($decl as $d) {
                $mark = in_array($d['key'], $acc, true) ? '<b>X</b>' : '&nbsp;'; // the report font has no tick glyph: a boxed cell with X reads as a tick box
                $out .= '<tr><td class="tick" style="width:24px;text-align:center">'.$mark.'</td><td>'.$this->e($lang === 'bn' ? ($d['text_bn'] ?: $d['text_en']) : ($d['text_en'] ?: $d['text_bn'])).'</td></tr>';
            }
            $out .= '</tbody></table></div>';
        }
        $out .= '<div class="foot">* '.$t('CEO সংশোধন', 'CEO adjustment').'. '.$t('সিস্টেম থেকে পাওয়া সংখ্যা রিপোর্ট তৈরির সময়ের তথ্য।', 'System figures are as of the time the report was prepared.').'</div>';

        return $out.'</body></html>';
    }

    private function css(bool $print): string
    {
        $font = '';
        if ($print) {
            foreach ([400 => 'HindSiliguri-400.ttf', 700 => 'HindSiliguri-700.ttf'] as $w => $f) {
                $path = resource_path('fonts/report/'.$f);
                if (is_file($path)) {
                    $font .= "@font-face{font-family:'RptHind';font-weight:$w;src:url(data:font/ttf;base64,".base64_encode((string) file_get_contents($path)).") format('truetype');}";
                }
            }
        }

        return $font.'body{font-family:'.($print ? "'RptHind'," : '').'hind,sans-serif;font-size:11pt;color:#111;margin:0;padding:'.($print ? '14mm' : '0').'}h1{font-size:20pt;margin:0;text-align:center}'
            .'.head{text-align:center;border-bottom:2px solid #111;padding-bottom:6px;margin-bottom:8px}.co{font-size:14pt;font-weight:bold}.addr{font-size:10pt;color:#333}'
            .'table{border-collapse:collapse;width:100%}.meta td{padding:3px 6px;font-size:10pt;border:1px solid #bbb}.sec{margin-top:12px;page-break-inside:auto}.sh{padding:6px 8px;font-weight:bold;font-size:12pt;text-align:left}'
            .'.grid th{padding:5px 6px;text-align:left;font-size:10.5pt}.ch{font-size:10pt}.grid td{border:1px solid #888;padding:6px 6px;font-size:10.5pt;vertical-align:top;height:20px}.grid tr{page-break-inside:avoid}'
            .'.r{text-align:right}.n{width:28px;text-align:center}.tot td{font-weight:bold;background:#f1f1f1}.empty{text-align:center;color:#777}.adj{color:#b91c1c;font-weight:bold}'
            .'.note{font-size:9pt;color:#444;margin-top:3px}.foot{margin-top:14px;font-size:9pt;color:#444}.bar{text-align:right;margin-bottom:10px}.bar button{padding:8px 16px;font-size:12pt}'
            .'@media print{.noprint{display:none}@page{size:A4;margin:12mm}body{padding:0}.grid th{-webkit-print-color-adjust:exact;print-color-adjust:exact}.tot td{-webkit-print-color-adjust:exact;print-color-adjust:exact}}';
    }

    /** A4 PDF bytes. A Draft watermark is printed on drafts so a draft can never be mistaken for the submitted report. */
    public function pdf(array $p, string $lang = 'bn'): string
    {
        $tmp = storage_path('app/mpdf');
        if (! is_dir($tmp)) {
            @mkdir($tmp, 0775, true);
        }
        $d = (new \Mpdf\Config\ConfigVariables())->getDefaults();
        $f = (new \Mpdf\Config\FontVariables())->getDefaults();
        $m = new \Mpdf\Mpdf(['mode' => 'utf-8', 'format' => 'A4', 'tempDir' => $tmp, 'fontDir' => array_merge($d['fontDir'], [resource_path('fonts/report')]),
            'fontdata' => $f['fontdata'] + ['hind' => ['R' => 'HindSiliguri-400.ttf', 'B' => 'HindSiliguri-700.ttf', 'useOTL' => 0xFF, 'useKashida' => 0]], 'default_font' => 'hind',
            'margin_left' => 12, 'margin_right' => 12, 'margin_top' => 12, 'margin_bottom' => 16, 'autoScriptToLang' => true, 'autoLangToFont' => false]);
        $m->SetTitle($p['report']->reference);
        $m->SetCreator('LSIT Business OS');
        if ($p['report']->status === 'draft') {
            $m->SetWatermarkText($lang === 'en' ? 'DRAFT' : 'খসড়া', 0.08);
            $m->showWatermarkText = true;
        }
        $m->SetHTMLFooter('<div style="text-align:center;font-size:8pt;color:#555">'.$this->e($p['report']->reference).' · {PAGENO} / {nbpg}</div>');
        $m->WriteHTML($this->html($p, $lang, false));

        return $m->Output('', 'S');
    }
}
