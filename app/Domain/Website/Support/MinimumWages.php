<?php

namespace App\Domain\Website\Support;

/**
 * Monthly minimum wages by state for the website's statutory bonus calculator (owner, 2026-11-29: "statutory bonus
 * calculator … as per latest compliance, state wise minimum wage"). Under the Code on Wages, 2019 bonus is worked out
 * on wages of at most ₹7,000 a month or the minimum wage, whichever is higher (S.O. 4710(E); the BONUS rule's
 * calculation_ceiling_rule = max_with_minimum_wage), so the calculator offers each state's latest figure.
 *
 * A state fixes many rates (by scheduled employment, zone and skill) and revises them, often twice a year with the
 * dearness allowance. The table holds one general rate per state and skill (the category says which) with its date and
 * source; a figure not confirmed is left out (null), and the visitor types it. Payroll does not read this table: the
 * bonus run still asks for the minimum wage (BonusBasis::MINIMUM_WAGE).
 *
 * Website administrators may replace the table on a bonus calculator block (Website → Pages → the block's "Minimum wages",
 * "Set on this page"); forBlock() reads that, else TABLE. Research: docs/compliance-research/2026-11-29-website-calculators/.
 */
final class MinimumWages
{
    public const SKILLS = ['unskilled' => 'Unskilled', 'semi_skilled' => 'Semi-skilled', 'skilled' => 'Skilled', 'highly_skilled' => 'Highly skilled'];

    /**
     * The Central Government's rates (Labour Bureau VDA order, for establishments where the Centre is the appropriate
     * government), by area: A the large cities, B the other cities, C the rest.
     */
    public const CENTRAL_AREAS = [
        'CENTRAL_A' => 'Central sphere, area A (large cities)',
        'CENTRAL_B' => 'Central sphere, area B (other cities)',
        'CENTRAL_C' => 'Central sphere, area C (elsewhere)',
    ];

    /**
     * code => [unskilled, semi_skilled, skilled, highly_skilled (₹ a month, null = not held), from (Y-m-d), category, source, basis].
     * Research 2026-11-29 (docs/compliance-research/2026-11-29-website-calculators/notes.md). Daily rates are shown a month
     * as daily × 26 unless the state notifies a monthly rate. "basis": official (the notification, on a government site
     * or a copy of it) or secondary (an aggregator; to be checked against the notification). Lakshadweep: none confirmed.
     */
    private const TABLE = [
        'CENTRAL_A' => [21840, 24258, 26624, 28886, '2026-10-01', 'Construction and maintenance (daily 840/933/1024/1111 × 26)', 'https://www.staffnews.in/wp-content/uploads/2026/10/VDA-orders-October-2026-1pdf-9791964ced2b51542c85580f7aec897b-6.pdf', 'official'],
        'CENTRAL_B' => [18304, 20644, 24258, 26624, '2026-10-01', 'Construction and maintenance (daily 704/794/933/1024 × 26)', 'https://www.staffnews.in/wp-content/uploads/2026/10/VDA-orders-October-2026-1pdf-9791964ced2b51542c85580f7aec897b-6.pdf', 'official'],
        'CENTRAL_C' => [14690, 17186, 20644, 24258, '2026-10-01', 'Construction and maintenance (daily 565/661/794/933 × 26)', 'https://www.staffnews.in/wp-content/uploads/2026/10/VDA-orders-October-2026-1pdf-9791964ced2b51542c85580f7aec897b-6.pdf', 'official'],
        'AN' => [17160, 19266, 22464, 24622, '2026-07-01', 'All employments (daily 660/741/864/947 × 26)', 'https://labour.and.nic.in/webPages/pdf/Minimum_wage_w.e.f%2001-07-2026.pdf', 'official'],
        'AP' => [12871.20, 13057.20, 13691.20, 13893.20, '2026-10-01', 'Shops and establishments, Zone I (by job title)', 'https://www.dcpsol.com/andhra-pradesh-minimum-wage-cpi-vda-revision-october-2026', 'secondary'],
        'AR' => [6000, 6300, 6600, null, '2016-04-01', 'Area I (the latest notification found)', 'https://simpliance.in/uploads/notifdocs/92/Arunachal%20Pradesh%20Minimum%20Wages%20Notification%201st%20April%202016.pdf', 'secondary'],
        'AS' => [10543.39, 12257.43, 15322.74, 19709.98, '2026-01-01', 'All employments, including shops', 'https://labourcommissioner.assam.gov.in/document-details/minimum-wage-notifications', 'official'],
        'BR' => [11518, 11934, 14560, 17732, '2026-10-01', 'All employments (daily 443/459/560/682 × 26)', 'https://www.sgcms.com/regulatory-updates/wp-content/uploads/2026/11/1793930749572-Bihar_Notification_regarding_revision_of_VDA_and_minimumwages_for_01stOct2026.pdf', 'official'],
        'CG' => [11534.48, 12184.48, 12964.48, 13744.48, '2026-10-01', 'Zone A, Schedule Kha (including shops)', 'https://shramevjayate.cg.gov.in/WebDocs/CG_Labour_Minimum_Wages_2026.pdf', 'official'],
        'CH' => [14737, 14887, 15187, 15812, '2026-04-01', 'All employments (grade II rates)', 'https://www.dcpsol.com/chandigarh-minimum-wages-notification-april-2026-wage-revision', 'secondary'],
        'DH' => [13351, 13637, 13897, null, '2026-10-01', 'All employments (daily 513.50/524.50/534.50 × 26)', 'https://www.sgcms.com/regulatory-updates/wp-content/uploads/2026/11/1793882644835-Daman___DIU_Minimumm_wages_1st_Oct_2026_.pdf', 'official'],
        'DL' => [18456, 20371, 22411, null, '2025-04-01', 'All employments (no later DA order found)', 'https://labour.delhi.gov.in/sites/default/files/Labour/generic_multiple_files/da15april2025.pdf', 'official'],
        'GA' => [14716, 16302, 17732, null, '2026-10-01', 'Shops and establishments, Zone A (daily 566/627/682 × 26)', 'https://labour.goa.gov.in/wp-content/uploads/2026/11/October%202026VDA.pdf', 'official'],
        'GJ' => [13637, 13897, 14209, null, '2026-10-01', 'Shops and establishments, Zone I (daily 524.50/534.50/546.50 × 26)', 'https://col.gujarat.gov.in/Portal/News/1643_3_Circular105102026.pdf', 'official'],
        'HP' => [12750, 13470, 14790, 15390, '2025-04-01', 'Shops, non-tribal areas (monthly as notified)', 'https://www.sgcms.com/regulatory-updates/wp-content/uploads/2025/07/Himachal-Pradesh-w-e-f-01-04-2025-NEW.pdf', 'official'],
        'HR' => [15220.71, 16780.74, 18500.81, 19425.85, '2026-04-01', 'All employments', 'https://www.sgcms.com/regulatory-updates/wp-content/uploads/2026/04/HAMWA2026Sep4.pdf', 'official'],
        'JH' => [13586, 14253, 18782, 21656, '2026-10-01', 'Category A', 'https://www.sgcms.com/regulatory-updates/wp-content/uploads/2026/10/Jharkhand_Minimum-Wages-Notification-October-2026.pdf', 'official'],
        'JK' => [8086, 10400, 12558, 14352, '2022-10-17', 'All employments (daily 311/400/483/552 × 26; the latest found)', 'https://rgp.jk.gov.in/pdf/SRO/SRO-2022/S.%20O.%20%20513%20%202022%20%20%20PDF.pdf', 'official'],
        'KA' => [24407.23, 26744.87, 29316.27, 32144.82, '2026-05-22', 'General schedule, Zone 1', 'https://www.dcpsol.com/karnataka-minimum-wages-may-2026', 'secondary'],
        'KL' => [14442, 14862, 15072, 15282, '2026-09-01', 'Shops, Category A (by grade; DA changes monthly)', 'https://www.dcpsol.com/kerala-minimum-wages-cpi-notification-july-2026-vda-revision', 'secondary'],
        'LA' => [11700, null, 14950, 21710, '2022-11-02', 'All employments (daily 450/575/835 × 26; no semi-skilled rate)', 'https://cdnbbsr.s3waas.gov.in/s395192c98732387165bf8e396c0f2dad2/uploads/2022/11/2022110484.pdf', 'official'],
        'MH' => [14155, 14990, 15766, null, '2026-07-01', 'Shops and commercial establishments, Zone I (July–December 2026)', 'https://mahakamgar.maharashtra.gov.in/Upload/PDF/DA%20July%202026%20to%20Dec%202026.pdf', 'official'],
        'ML' => [14664, 15808, 16900, 18018, '2026-10-01', 'All employments (daily 564/608/650/693 × 26)', 'https://www.sgcms.com/regulatory-updates/wp-content/uploads/2026/10/Meghalaya_-Revised-Minimum-Wages-Rates-effective-from-1st-October2026.pdf', 'official'],
        'MN' => [12000, 13200, 14400, null, '2025-02-27', 'Shops (monthly as notified)', 'https://simpliance.in/uploads/notifdocs/2653/the-manipur-minimum-wages-notification-mar-2025.pdf', 'official'],
        'MP' => [12575, 13571, 15294, 16919, '2026-10-01', 'General rates', 'https://www.sgcms.com/regulatory-updates/wp-content/uploads/2026/10/Madhya-Pradesh-Minimum-Wages-VDA-Revised-Rates-Effective-01.10.2026-to-31.03.2027.pdf', 'official'],
        'MZ' => [10920, 11960, 14820, 18980, '2023-04-01', 'General (daily 420/460/570/730 × 26; the latest found)', 'https://lesde.mizoram.gov.in/post/the-minimum-wages-rate-revised-2023', 'official'],
        'NL' => [4576, 5460, 6110, null, '2019-06-14', 'Shops (daily 176/210/235 × 26; a revision is pending)', 'https://www.dcpsol.com/nagaland-minimum-wages-jun-2019', 'secondary'],
        'OD' => [12428, 13728, 15028, 16328, '2026-10-01', 'All employments (daily 478/528/578/628 × 26)', 'https://labourdirectorate.odisha.gov.in/sites/default/files/2026-10/8393.pdf', 'official'],
        'PB' => [13486, 14383, 15414, 16601, '2026-05-01', 'All employments', 'https://labourlawindia.com/wp-content/uploads/2026/10/punjab-minimum-wages-notification-no-labour-labomiwa-1-2021-4l-260032-166-1-may-2026.pdf', 'official'],
        'PY' => [12589, 12650, 12700, 13153, '2026-04-01', 'Shops (basic + DA, by job title)', 'https://styandptg.py.gov.in/2026/MAY/ORDINARY/19/19%20Notifications%20dt%2012-05-2026.pdf', 'official'],
        'RJ' => [7410, 7722, 8034, 9334, '2023-01-01', 'All employments (the latest found)', 'https://comply4hr.com/noti/2016/RAJMWA2024Dec13.pdf', 'official'],
        'SK' => [13000, 13520, 13910, 14690, '2022-07-11', 'Including shops, up to 8,000 ft (daily 500/520/535/565 × 26; the latest found)', 'https://labour.sikkim.gov.in/Uploads/AllFiles/140.pdf', 'official'],
        'TG' => [16000, 17000, 18500, 20000, '2026-06-01', 'All employments, Zone I', 'https://teamleaseregtech.com/updates/article/56455/telangana-govt-issued-the-revision-of-minimum-wages-across-all-employments-effective-june-01-2026/', 'secondary'],
        'TN' => [14044, 14120, 14182, 14743, '2026-04-01', 'Shops, Zone A (basic + VDA, by job title)', 'https://www.dcpsol.com/tamil-nadu-minimum-wages-april-2026', 'secondary'],
        'TR' => [8077, 8860, 9909, null, '2026-04-01', 'Shops and establishments', 'https://labour.tripura.gov.in/sites/default/files/2026-06/TSE-VDA-APRIL-2026.pdf', 'official'],
        'UK' => [13173, 13914, 14657, null, '2026-10-01', 'Shops, towns of 1 lakh or more (basic + VDA)', 'https://cdnbbsr.s3waas.gov.in/s36547884cea64550284728eb26b0947ef/uploads/2026/10/20261017211345996.pdf', 'secondary'],
        'UP' => [13883.59, 15271.41, 17106.39, null, '2026-10-01', 'Category I (Gautam Buddh Nagar, Ghaziabad)', 'https://uplabour.gov.in/lc/MediaGallery/TickerScrolls/MinWages_VDAin74sheduledemploymentdated21-10-2026.pdf', 'official'],
        'WB' => [10558, 11615, 12777, 14054, '2026-07-01', 'Shops, Zone A (July–December 2026)', 'https://www.sgcms.com/regulatory-updates/wp-content/uploads/2026/06/WB_MINIMUM_WAGES_JULY_2026.pdf', 'official'],
    ];

    /** The name shown for each code (states and union territories from config, then the Central sphere). */
    public static function names(): array
    {
        return self::CENTRAL_AREAS + (array) config('peopleos.compliance.states');
    }

    /**
     * Every state with the minimum wages held for it.
     *
     * @return array<string, array{name: string, unskilled: int|float|null, semi_skilled: int|float|null, skilled: int|float|null, highly_skilled: int|float|null, from: ?string, category: string, source: ?string, basis: ?string}>
     */
    public static function table(): array
    {
        $out = [];
        foreach (self::names() as $code => $name) {
            [$unskilled, $semi, $skilled, $high, $from, $category, $source, $basis] = self::TABLE[$code] ?? [null, null, null, null, null, '', null, null];
            $out[$code] = ['name' => (string) $name, 'unskilled' => $unskilled, 'semi_skilled' => $semi, 'skilled' => $skilled, 'highly_skilled' => $high,
                'from' => $from, 'category' => $category, 'source' => $source, 'basis' => $basis];
        }

        return self::ordered($out);
    }

    /**
     * The minimum wages a bonus calculator block shows: the table set on the page ("wages" = page), else table(). Rows
     * are cleaned: a known code, whole positive rupees or null, a real date or null, an http(s) source or null.
     *
     * @param  array<string, mixed>  $data  the block's data
     * @return array<string, array<string, mixed>>
     */
    public static function forBlock(array $data): array
    {
        if (($data['wages'] ?? 'peopleos') !== 'page' || ! is_array($data['minimum_wages'] ?? null)) {
            return self::table();
        }
        $names = self::names();
        $out = [];
        foreach ($data['minimum_wages'] as $row) {
            $code = is_array($row) ? (string) ($row['state'] ?? '') : '';
            if (! isset($names[$code])) {
                continue;
            }
            $amount = fn (string $key) => is_numeric($row[$key] ?? null) && (float) $row[$key] > 0 ? round((float) $row[$key], 2) + 0 : null;
            $from = is_string($row['from'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}$/', substr($row['from'], 0, 10)) ? substr($row['from'], 0, 10) : null;
            $source = is_string($row['source'] ?? null) && preg_match('~^https?://~i', trim($row['source'])) ? trim($row['source']) : null;
            $out[$code] = ['name' => (string) $names[$code], 'unskilled' => $amount('unskilled'), 'semi_skilled' => $amount('semi_skilled'), 'skilled' => $amount('skilled'),
                'highly_skilled' => $amount('highly_skilled'), 'from' => $from, 'category' => mb_substr(trim((string) ($row['category'] ?? '')), 0, 120), 'source' => $source, 'basis' => null];
        }

        return self::ordered($out);
    }

    /** In the order the picker lists them: the Central sphere's areas first, then the states and UTs by name. */
    private static function ordered(array $table): array
    {
        $state = fn (string $code) => ! isset(self::CENTRAL_AREAS[$code]);
        uksort($table, fn ($a, $b) => [$state($a), $state($a) ? $table[$a]['name'] : $a] <=> [$state($b), $state($b) ? $table[$b]['name'] : $b]);

        return $table;
    }

    /** The table as the page editor's rows (Website → the bonus block → Minimum wages). */
    public static function rows(): array
    {
        return array_values(array_map(fn (string $code, array $row) => ['state' => $code] + array_intersect_key($row, array_flip(['unskilled', 'semi_skilled', 'skilled', 'highly_skilled', 'from', 'category', 'source'])),
            array_keys(self::table()), self::table()));
    }

    /** How many states have at least one figure held, and the latest date among them. */
    public static function coverage(array $table): array
    {
        $held = array_filter($table, fn (array $row) => array_filter(array_intersect_key($row, self::SKILLS)) !== []);

        return ['held' => count($held), 'of' => count($table), 'latest' => collect($held)->pluck('from')->filter()->max()];
    }
}
