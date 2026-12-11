<?php

namespace App\Services\Education\MonthlyReport;

use App\Exceptions\RuleViolation;

/**
 * The monthly report layout is DATA (LSIT-010H-01): sections -> columns -> rows. Published versions are never edited.
 * Calculations are a closed list of operators (add, sub, total row); nothing here evaluates user supplied code.
 */
class ReportTemplates
{
    public const TYPES = ['text', 'long_text', 'integer', 'decimal', 'currency', 'percentage', 'date', 'dropdown', 'staff', 'course', 'calculated'];
    public const NUMERIC = ['integer', 'decimal', 'currency', 'percentage', 'calculated'];
    public const OPS = ['add', 'sub'];
    public const COLORS = ['#1D4ED8', '#0F766E', '#166534', '#9A3412', '#6D28D9', '#155E75', '#4338CA', '#065F46', '#9F1239'];
    public const ROW_SOURCES = ['course_categories', 'staff', 'expense_categories'];

    private function col(string $key, string $bn, string $en, string $type = 'integer', array $x = []): array
    {
        return ['key' => $key, 'title_bn' => $bn, 'title_en' => $en, 'type' => $type] + $x;
    }

    private function row(string $key, string $bn, string $en, array $cells = [], array $x = []): array
    {
        return ['key' => $key, 'label_bn' => $bn, 'label_en' => $en, 'cells' => $cells] + $x;
    }

    /** The tick-mark list on the last page. The manager must tick every line before the report can be sent to the CEO. */
    public function defaultDeclarations(): array
    {
        $d = fn (string $k, string $bn, string $en) => ['key' => $k, 'text_bn' => $bn, 'text_en' => $en];

        return [
            $d('bank', 'রিপোর্টে পুরো মাসের ব্যাংকিং আয়-ব্যয়ের হিসাব দিয়েছি।', 'I have given the full month\'s banking income and expense in this report.'),
            $d('bkash', 'রিপোর্টে পুরো মাসের বিকাশের আয়-ব্যয়ের হিসাব দিয়েছি।', 'I have given the full month\'s bKash income and expense in this report.'),
            $d('equipment', 'সকল ক্ষতিগ্রস্ত (নষ্ট) সরঞ্জাম আইটি সলিউশন টিমকে বুঝিয়ে দিয়েছি।', 'I have handed all damaged equipment over to the IT Solution team.'),
            $d('no_personal', 'কোম্পানির আয়-ব্যয়ের হিসাবের অ্যাকাউন্টগুলোতে আমার নিজের ব্যক্তিগত কোনো নগদ হিসাব নেই।', 'The company income and expense accounts hold none of my own personal cash.'),
            $d('correct', 'রিপোর্টের সবকিছু সঠিক ও নির্ভুল।', 'Everything in this report is correct and accurate.'),
            $d('cash_match', 'হাতে থাকা ক্যাশ, ব্যাংক ও বিকাশের প্রকৃত ব্যালেন্স রিপোর্টের সঙ্গে মিলিয়ে দেখেছি।', 'I have checked the real cash in hand, bank and bKash balances against this report.'),
            $d('all_sections', 'সব ৯টি অংশ দেখেছি; সিস্টেম থেকে পাওয়া যায়নি এমন ঘর হয় সঠিকভাবে হাতে লিখেছি, নয়তো ইচ্ছা করে ফাঁকা রেখেছি।', 'I have reviewed all 9 sections; figures the system could not supply are either entered correctly by hand or left empty on purpose.'),
            $d('locked', 'আমি জানি জমা দেওয়ার পর রিপোর্ট লক হয়ে যাবে এবং শুধু CEO সংশোধন করতে পারবেন।', 'I understand the report locks once submitted and only the CEO can correct it.'),
        ];
    }

    /** Version 1: the nine sections of the owner's paper report, in the original order and wording. */
    public function defaultStructure(): array
    {
        $lbl = fn (string $bn, string $en) => $this->col('label', $bn, $en, 'text', ['role' => 'label']);
        $auto = fn (string $s) => ['source' => 'auto:'.$s];
        $num = static fn (string $s) => ['count' => ['source' => 'auto:'.$s]];

        $expense = [
            ['marketing', 'মার্কেটিং খরচ', 'Marketing expense', ['marketing', 'মার্কেটিং', 'advert', 'বিজ্ঞাপন', 'boost']],
            ['rent', 'অফিস ভাড়া', 'Office rent', ['rent', 'ভাড়া']],
            ['electricity', 'বিদ্যুৎ বিল', 'Electricity bill', ['electric', 'বিদ্যুৎ', 'power']],
            ['salary', 'কর্মীদের বেতন', 'Staff salary', ['salary', 'salaries', 'বেতন', 'wage']],
            ['mobile', 'মোবাইল খরচ', 'Mobile expense', ['mobile', 'মোবাইল', 'recharge', 'সিম']],
            ['cashback', 'ক্যাশব্যাক/জরিমানা', 'Cashback / fine', ['cashback', 'cash back', 'fine', 'penalty', 'ক্যাশব্যাক', 'জরিমানা']],
            ['wifi', 'Wi-Fi বিল', 'Wi-Fi bill', ['wifi', 'wi-fi', 'internet', 'ইন্টারনেট', 'ওয়াইফাই']],
        ];
        $expRows = array_map(fn ($e) => $this->row($e[0], $e[1], $e[2], ['amount' => ['source' => 'auto:expense_match']], ['match' => $e[3]]), $expense);
        $expRows[] = $this->row('other', 'অন্যান্য', 'Other', ['amount' => ['source' => 'auto:expense_other']]);
        $expRows[] = $this->row('total', 'মোট খরচ', 'Total expense', [], ['kind' => 'total']);

        return ['declarations' => $this->defaultDeclarations(), 'sections' => [
            ['key' => 'admission', 'title_bn' => 'ভর্তি, অফিস ভিজিট ও লিড', 'title_en' => 'Admission, office visitors and leads', 'color' => '#1D4ED8',
                'columns' => [$lbl('বিবরণ', 'Description'), $this->col('count', 'সংখ্যা', 'Number')],
                'rows' => [
                    $this->row('new_customers', 'নতুন কাস্টমার', 'New customers', $num('new_customers')),
                    $this->row('old_customers', 'পুরাতন কাস্টমার', 'Existing customers', $num('old_customers')),
                    $this->row('departed', 'বিদায় কাস্টমার', 'Departed customers', $num('departed')),
                    $this->row('current_total', 'বর্তমান মোট কাস্টমার', 'Current total customers', $num('current_total')),
                    $this->row('visitors', 'অফিস ভিজিটর', 'Office visitors', $num('visitors')),
                    $this->row('leads', 'লিড', 'Leads', $num('leads')),
                    $this->row('active_leads', 'সক্রিয় লিড', 'Active leads', $num('active_leads')),
                ]],
            ['key' => 'services', 'title_bn' => 'কোন সেবায় কত কাস্টমার', 'title_en' => 'Customers by service', 'color' => '#0F766E', 'allow_add_rows' => true, 'rows_from' => 'course_categories', 'row_defaults' => ['new' => ['source' => 'auto:category_new'], 'old' => ['source' => 'auto:category_old']],
                'columns' => [$lbl('সেবার নাম', 'Service'), $this->col('new', 'নতুন', 'New'), $this->col('old', 'পুরাতন', 'Existing'), $this->col('total', 'মোট', 'Total', 'calculated', ['calc' => ['op' => 'add', 'cols' => ['new', 'old']]])],
                'rows' => []],
            ['key' => 'sales', 'title_bn' => 'বিক্রয় ও ক্যাশ', 'title_en' => 'Sales and cash', 'color' => '#166534',
                'columns' => [$lbl('বিবরণ', 'Description'), $this->col('amount', 'টাকা', 'Amount (BDT)', 'currency')],
                'rows' => [
                    $this->row('new_sales', 'নতুন মোট বিক্রয়', 'New total sales', ['amount' => $auto('new_sales')]),
                    $this->row('new_cash', 'নতুন মোট ক্যাশ আদায়', 'New total cash collected', ['amount' => $auto('new_cash')]),
                    $this->row('new_due', 'নতুন বাকি', 'New due', ['amount' => $auto('new_due')]),
                    $this->row('old_cash', 'পুরাতন ক্যাশ আদায়', 'Old cash collected', ['amount' => $auto('old_cash')]),
                    $this->row('current_cash', 'বর্তমান ক্যাশ', 'Current cash', ['amount' => $auto('current_cash')]),
                    $this->row('current_due', 'বর্তমান বাকি', 'Current due', ['amount' => $auto('current_due')]),
                ]],
            ['key' => 'expenses', 'title_bn' => 'খরচ', 'title_en' => 'Expenses', 'color' => '#9A3412', 'allow_add_rows' => true,
                'columns' => [$lbl('খাত', 'Head'), $this->col('amount', 'পরিমাণ', 'Amount (BDT)', 'currency'), $this->col('comment', 'মন্তব্য', 'Comment', 'text')],
                'rows' => $expRows],
            ['key' => 'equipment', 'title_bn' => 'অফিস সরঞ্জামের হিসাব', 'title_en' => 'Office equipment', 'color' => '#6D28D9', 'allow_add_rows' => true,
                'columns' => [$this->col('in_item', 'অফিসে এসেছে', 'Came into the office', 'text'), $this->col('in_qty', 'সংখ্যা', 'Number'),
                    $this->col('out_item', 'অফিস থেকে বাইরে হয়েছে', 'Went out of the office', 'text'), $this->col('out_qty', 'সংখ্যা', 'Number')],
                'rows' => [$this->row('r1', '', '', []), $this->row('r2', '', '', []), $this->row('r3', '', '', [])]],
            ['key' => 'attendance', 'title_bn' => 'কর্মকর্তা ও কর্মচারী উপস্থিতি/অনুপস্থিতি', 'title_en' => 'Staff attendance / absence', 'color' => '#155E75', 'allow_add_rows' => true, 'rows_from' => 'staff',
                'columns' => [$lbl('কর্মকর্তা ও কর্মচারীর নাম', 'Staff name'), $this->col('present', 'উপস্থিতি সংখ্যা', 'Days present'), $this->col('absent', 'অনুপস্থিতি সংখ্যা', 'Days absent'), $this->col('comment', 'মন্তব্য', 'Comment', 'text')],
                'rows' => []],
            ['key' => 'skills', 'title_bn' => 'কর্মকর্তা/কর্মচারী নতুন দক্ষতা', 'title_en' => 'New skills of staff', 'color' => '#4338CA', 'allow_add_rows' => true,
                'columns' => [$this->col('name', 'নাম', 'Name', 'staff'), $this->col('skill', 'দক্ষতা', 'Skill', 'text')],
                'rows' => [$this->row('r1', '', '', []), $this->row('r2', '', '', []), $this->row('r3', '', '', [])]],
            ['key' => 'totals', 'title_bn' => 'মোট আয় ও ব্যয়', 'title_en' => 'Total income and expense', 'color' => '#065F46',
                'columns' => [$this->col('income', 'মোট আয়', 'Total income', 'currency'), $this->col('expense', 'মোট ব্যয়', 'Total expense', 'currency'),
                    $this->col('profit', 'লাভ/ক্ষতি', 'Profit / loss', 'calculated', ['calc' => ['op' => 'sub', 'cols' => ['income', 'expense']]])],
                'rows' => [$this->row('month', 'এই মাস', 'This month', ['income' => $auto('total_income'), 'expense' => $auto('total_expense')])]],
            ['key' => 'problems', 'title_bn' => 'এই মাসের সমস্যা কি', 'title_en' => 'Problems of this month', 'color' => '#9F1239', 'allow_add_rows' => true, 'serial' => true,
                'columns' => [$this->col('text', 'সমস্যার বিবরণ', 'Problem', 'long_text')],
                'rows' => array_map(fn ($i) => $this->row('p'.$i, '', '', []), range(1, 10))],
        ]];
    }

    // ------------------------------------------------------------ validation

    /** Normalise a structure coming from the builder. Throws 422 with a plain message; never trusts operators or types. */
    public function validate(array $s): array
    {
        $secs = $s['sections'] ?? null;
        if (! is_array($secs) || $secs === [] || count($secs) > 40) {
            throw new RuleViolation('invalid_template', 'The template needs between 1 and 40 sections.', 422);
        }
        $out = [];
        $seen = [];
        foreach (array_values($secs) as $i => $sec) {
            $key = $this->key($sec['key'] ?? '', 'section');
            if (isset($seen[$key])) {
                throw new RuleViolation('invalid_template', 'Section keys must be unique ('.$key.').', 422);
            }
            $seen[$key] = true;
            $title = trim((string) ($sec['title_bn'] ?? '')).trim((string) ($sec['title_en'] ?? ''));
            if ($title === '') {
                throw new RuleViolation('invalid_template', 'Every section needs a title.', 422);
            }
            $color = (string) ($sec['color'] ?? '#1D4ED8');
            if (! preg_match('/^#[0-9A-Fa-f]{6}$/', $color)) {
                throw new RuleViolation('invalid_template', 'Section colour must look like #1D4ED8.', 422);
            }
            $cols = $this->columns($sec['columns'] ?? [], $key);
            $rows = $this->rows($sec['rows'] ?? [], $cols, $key);
            $from = $sec['rows_from'] ?? null;
            if ($from !== null && ! in_array($from, self::ROW_SOURCES, true)) {
                throw new RuleViolation('invalid_template', 'Unknown row source.', 422);
            }
            $rd = [];
            foreach ((array) ($sec['row_defaults'] ?? []) as $c => $def) {
                $src = (string) ($def['source'] ?? '');
                if (in_array($c, array_column($cols, 'key'), true) && preg_match('/^auto:[a-z_]{2,40}$/', $src)) {
                    $rd[$c] = ['source' => $src];
                }
            }
            $out[] = ['key' => $key, 'row_defaults' => $rd, 'title_bn' => mb_substr(trim((string) ($sec['title_bn'] ?? '')), 0, 160), 'title_en' => mb_substr(trim((string) ($sec['title_en'] ?? '')), 0, 160),
                'color' => strtoupper($color), 'columns' => $cols, 'rows' => $rows, 'allow_add_rows' => (bool) ($sec['allow_add_rows'] ?? false), 'serial' => (bool) ($sec['serial'] ?? false),
                'rows_from' => $from, 'order' => $i + 1];
        }

        $decl = [];
        $dseen = [];
        foreach (array_values((array) ($s['declarations'] ?? [])) as $d) {
            $dk = $this->key($d['key'] ?? '', 'declaration');
            if (isset($dseen[$dk])) {
                throw new RuleViolation('invalid_template', 'Declaration keys must be unique ('.$dk.').', 422);
            }
            $dseen[$dk] = true;
            $bn = mb_substr(trim((string) ($d['text_bn'] ?? '')), 0, 400);
            $en = mb_substr(trim((string) ($d['text_en'] ?? '')), 0, 400);
            if ($bn.$en === '') {
                throw new RuleViolation('invalid_template', 'Every declaration needs some text.', 422);
            }
            $decl[] = ['key' => $dk, 'text_bn' => $bn, 'text_en' => $en];
        }
        if (count($decl) > 20) {
            throw new RuleViolation('invalid_template', 'A template can have at most 20 declarations.', 422);
        }

        return ['declarations' => $decl, 'sections' => $out];
    }

    private function key(mixed $k, string $what): string
    {
        $k = (string) $k;
        if (! preg_match('/^[a-z][a-z0-9_]{0,39}$/', $k)) {
            throw new RuleViolation('invalid_template', 'A '.$what.' key must be lower-case letters, digits or underscore.', 422);
        }

        return $k;
    }

    private function columns(array $cols, string $sec): array
    {
        if ($cols === [] || count($cols) > 12) {
            throw new RuleViolation('invalid_template', 'Section '.$sec.' needs between 1 and 12 columns.', 422);
        }
        $out = [];
        $seen = [];
        foreach (array_values($cols) as $c) {
            $key = $this->key($c['key'] ?? '', 'column');
            if (isset($seen[$key])) {
                throw new RuleViolation('invalid_template', 'Column keys must be unique in '.$sec.' ('.$key.').', 422);
            }
            $seen[$key] = true;
            $type = (string) ($c['type'] ?? 'text');
            if (! in_array($type, self::TYPES, true)) {
                throw new RuleViolation('invalid_template', 'Unknown field type '.$type.'.', 422);
            }
            if (trim((string) ($c['title_bn'] ?? '').(string) ($c['title_en'] ?? '')) === '') {
                throw new RuleViolation('invalid_template', 'Every column needs a title.', 422);
            }
            $col = ['key' => $key, 'title_bn' => mb_substr(trim((string) ($c['title_bn'] ?? '')), 0, 120), 'title_en' => mb_substr(trim((string) ($c['title_en'] ?? '')), 0, 120), 'type' => $type, 'required' => (bool) ($c['required'] ?? false)];
            if (($c['role'] ?? null) === 'label') {
                $col['role'] = 'label';
            }
            if ($type === 'dropdown') {
                $opts = array_values(array_filter(array_map(fn ($o) => mb_substr(trim((string) $o), 0, 80), (array) ($c['options'] ?? []))));
                if ($opts === []) {
                    throw new RuleViolation('invalid_template', 'A dropdown needs at least one option.', 422);
                }
                $col['options'] = array_slice($opts, 0, 50);
            }
            if ($type === 'calculated') {
                $calc = (array) ($c['calc'] ?? []);
                if (! in_array($calc['op'] ?? '', self::OPS, true) || ! is_array($calc['cols'] ?? null) || count($calc['cols']) < 2) {
                    throw new RuleViolation('invalid_template', 'A calculated field needs add or sub over at least two columns.', 422);
                }
                $col['calc'] = ['op' => $calc['op'], 'cols' => array_values(array_map('strval', $calc['cols']))];
            }
            $out[] = $col;
        }
        $keys = array_column($out, 'key');
        foreach ($out as $c) {
            if (isset($c['calc'])) {
                foreach ($c['calc']['cols'] as $k) {
                    $t = collect($out)->firstWhere('key', $k)['type'] ?? null;
                    if ($t === null || $k === $c['key'] || ! in_array($t, ['integer', 'decimal', 'currency', 'percentage'], true)) {
                        throw new RuleViolation('invalid_template', 'A calculation can only use number columns of the same section ('.$k.').', 422);
                    }
                }
            }
        }
        if (! in_array('label', array_column($out, 'role'), true) && $keys !== [] && ! collect($out)->contains(fn ($c) => ($c['role'] ?? null) === 'label')) {
            // a section without a label column is allowed (free-form rows such as equipment); nothing to do
        }

        return $out;
    }

    private function rows(array $rows, array $cols, string $sec): array
    {
        if (count($rows) > 200) {
            throw new RuleViolation('invalid_template', 'Too many default rows in '.$sec.'.', 422);
        }
        $ck = array_column($cols, 'key');
        $out = [];
        $seen = [];
        foreach (array_values($rows) as $r) {
            $key = $this->key($r['key'] ?? '', 'row');
            if (isset($seen[$key])) {
                throw new RuleViolation('invalid_template', 'Row keys must be unique in '.$sec.' ('.$key.').', 422);
            }
            $seen[$key] = true;
            $cells = [];
            foreach ((array) ($r['cells'] ?? []) as $c => $def) {
                if (! in_array($c, $ck, true)) {
                    continue; // a cell for a removed column is dropped, never an error
                }
                $src = (string) ($def['source'] ?? '');
                if ($src !== '' && ! preg_match('/^auto:[a-z_]{2,40}$/', $src)) {
                    throw new RuleViolation('invalid_template', 'Unknown data source.', 422);
                }
                if ($src !== '') {
                    $cells[$c] = ['source' => $src];
                }
            }
            $row = ['key' => $key, 'label_bn' => mb_substr(trim((string) ($r['label_bn'] ?? '')), 0, 160), 'label_en' => mb_substr(trim((string) ($r['label_en'] ?? '')), 0, 160), 'cells' => $cells];
            if (($r['kind'] ?? null) === 'total') {
                $row['kind'] = 'total';
            }
            if (! empty($r['match']) && is_array($r['match'])) {
                $row['match'] = array_slice(array_values(array_filter(array_map(fn ($m) => mb_strtolower(mb_substr(trim((string) $m), 0, 40)), $r['match']))), 0, 20);
            }
            $out[] = $row;
        }

        return $out;
    }

    // ------------------------------------------------------------ values

    /** Parse one submitted cell to its stored form. Returns null for empty. Currency is integer minor units. */
    public function cell(array $col, mixed $v, string $where): mixed
    {
        if ($v === null || (is_string($v) && trim($v) === '')) {
            return null;
        }
        $bad = fn () => new RuleViolation('invalid_value', 'Enter a valid value for '.$where.'.', 422, ['field' => $where]);
        switch ($col['type']) {
            case 'integer':
            case 'currency':
                if (is_string($v)) {
                    $v = strtr(trim($v), ['০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4', '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9']);
                }
                if (! is_numeric($v) || (float) $v != (int) $v || abs((float) $v) > 9.0e13) {
                    throw $bad();
                }

                return (int) $v;
            case 'decimal':
            case 'percentage':
                $v = is_string($v) ? strtr(trim($v), ['০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4', '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9']) : $v;
                if (! is_numeric($v) || abs((float) $v) > 1.0e12) {
                    throw $bad();
                }

                return (string) round((float) $v, 2);
            case 'date':
                if (! is_string($v) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) || ! checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4))) {
                    throw $bad();
                }

                return $v;
            case 'dropdown':
                if (! in_array((string) $v, $col['options'] ?? [], true)) {
                    throw $bad();
                }

                return (string) $v;
            case 'calculated':
                return null; // never accepted from a client
            default:
                if (! is_scalar($v)) {
                    throw $bad();
                }
                $max = $col['type'] === 'long_text' ? 4000 : 255;

                return mb_substr(trim((string) $v), 0, $max);
        }
    }

    /** Recompute calculated cells and total rows. Pure; used on every save and read. */
    public function calc(array $structure, array $data): array
    {
        foreach ($structure['sections'] as $sec) {
            $rows = $data[$sec['key']]['rows'] ?? [];
            $totalKeys = collect($sec['rows'])->where('kind', 'total')->pluck('key')->all();
            foreach ($rows as $i => $row) {
                foreach ($sec['columns'] as $c) {
                    if ($c['type'] === 'calculated') {
                        $rows[$i]['cells'][$c['key']] = $this->apply($c['calc'], $rows[$i]['cells'] ?? [], $sec['columns']);
                    }
                }
            }
            foreach ($rows as $i => $row) {
                if (! in_array($row['key'] ?? '', $totalKeys, true)) {
                    continue;
                }
                foreach ($sec['columns'] as $c) {
                    if (! in_array($c['type'], ['integer', 'decimal', 'currency', 'percentage', 'calculated'], true)) {
                        continue;
                    }
                    $vals = [];
                    foreach ($rows as $j => $o) {
                        if ($j !== $i && ! in_array($o['key'] ?? '', $totalKeys, true) && ($o['cells'][$c['key']] ?? null) !== null) {
                            $vals[] = $o['cells'][$c['key']];
                        }
                    }
                    $rows[$i]['cells'][$c['key']] = $vals === [] ? null : $this->fmt(array_sum(array_map('floatval', $vals)), $c['type']);
                }
            }
            $data[$sec['key']] = ['rows' => array_values($rows)];
        }

        return $data;
    }

    private function apply(array $calc, array $cells, array $cols): int|string|null
    {
        $vals = [];
        foreach ($calc['cols'] as $k) {
            $vals[] = $cells[$k] ?? null;
        }
        if (count(array_filter($vals, fn ($v) => $v !== null)) === 0) {
            return null;
        }
        $n = array_map(fn ($v) => (float) ($v ?? 0), $vals);
        $r = $calc['op'] === 'add' ? array_sum($n) : $n[0] - array_sum(array_slice($n, 1));
        $t = collect($cols)->firstWhere('key', $calc['cols'][0])['type'] ?? 'integer';

        return $this->fmt($r, $t);
    }

    private function fmt(float $v, string $type): int|string
    {
        return in_array($type, ['integer', 'currency', 'calculated'], true) && floor($v) == $v ? (int) $v : (string) round($v, 2);
    }
}
