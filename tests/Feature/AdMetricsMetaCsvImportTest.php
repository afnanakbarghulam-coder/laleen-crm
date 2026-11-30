<?php

namespace Tests\Feature;

use App\Models\AdCampaignMetric;
use App\Models\AdMetricImportLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class AdMetricsMetaCsvImportTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create([
            'name' => 'Afnan Admin',
            'email' => 'admin.meta.csv@laleen.qa',
            'role' => 'admin',
            'is_active' => true,
        ]);
    }

    /**
     * Build a full 27-column Meta Ads Manager CSV payload with UTF-8 BOM, 4 active campaigns
     * totaling exactly $907.24 USD / 210,861 impressions / 83,925 reach / 2,848 link clicks /
     * 7,281 all clicks / 987 results, plus 24 zero-spend inactive campaigns (= 28 total) and
     * a blank summary footer row.
     */
    private function buildSample28CampaignMetaCsv(string $start = '2026-11-01', string $end = '2026-11-30'): string
    {
        $headers = [
            'Reporting starts',
            'Reporting ends',
            'Campaign name',
            'Campaign delivery',
            'Attribution setting',
            'Results',
            'Result indicator',
            'Reach',
            'Frequency',
            'Cost per results',
            'Ad set budget',
            'Ad set budget type',
            'Amount spent (USD)',
            'Ends',
            'Impressions',
            'CPM (cost per 1,000 impressions) (USD)',
            'Link clicks',
            'shop_clicks',
            'CPC (cost per link click) (USD)',
            'CTR (link click-through rate)',
            'Clicks (all)',
            'CTR (all)',
            'CPC (all) (USD)',
            'Landing page views',
            'Cost per landing page view (USD)',
            'Results (initial)',
            'Results (initial) indicator',
        ];

        $indicator = 'actions:onsite_conversion.messaging_conversation_started_7d';

        $rows = [
            // 1. Active campaign with quoted commas, numeric budget 10 / Daily, Ongoing, non-null LPV & initial results
            [
                $start, $end, 'Frizzy, dry, ads', 'active', '7-day click or 1-day view',
                '420', $indicator, '35000', '2.571429', '0.952381',
                '10', 'Daily', '400.00', 'Ongoing', '90000',
                '4.444444', '1200', '12', '0.333333', '1.333333',
                '3000', '3.333333', '0.133333', '45', '8.888889',
                '410', $indicator,
            ],
            // 2. Active campaign with "Using ad set budget", budget type "0", Ends "1970-01-01", empty shop/lpv cells
            [
                $start, $end, '6 Services 99 QAR', 'active', '7-day click or 1-day view',
                '280', $indicator, '25000', '2.400000', '0.893714',
                'Using ad set budget', '0', '250.24', '1970-01-01', '60000',
                '4.170667', '800', '', '0.312800', '1.333333',
                '2100', '3.500000', '0.119162', '-', '',
                '', '',
            ],
            // 3. Active campaign with Lifetime budget and explicit end date
            [
                $start, $end, 'Hair Color Offer Nov', 'active', '7-day click or 1-day view',
                '187', $indicator, '15925', '2.565840', '0.839572',
                '200', 'Lifetime', '157.00', '2026-11-30', '40861',
                '3.842295', '548', '0', '0.286496', '1.341132',
                '1481', '3.624483', '0.106009', '', '',
                '180', $indicator,
            ],
            // 4. Paused mid-month campaign with spend > 0 and impressions > 0 (must appear in Active / With Spend!)
            [
                $start, $end, '7 Services 99 QAR', 'inactive', '7-day click or 1-day view',
                '100', $indicator, '8000', '2.500000', '1.000000',
                '15', 'Daily', '100.00', '1970-01-01', '20000',
                '5.000000', '300', '', '0.333333', '1.500000',
                '700', '3.500000', '0.142857', '', '',
                '', '',
            ],
        ];

        // Add 24 zero-spend, zero-impression inactive campaigns (total = 28)
        for ($i = 1; $i <= 24; $i++) {
            $rows[] = [
                $start, $end, sprintf('Legacy Inactive Campaign %02d', $i), 'inactive', '7-day click or 1-day view',
                '', '', '0', '0', '',
                'Using ad set budget', '0', '0', '1970-01-01', '0',
                '', '', '', '', '',
                '0', '0', '', '', '',
                '', '',
            ];
        }

        // Add a blank-campaign summary footer row that Meta Ads Manager exports include (MUST be ignored!)
        $rows[] = [
            $start, $end, '', '', '',
            '987', '', '83925', '2.512493', '0.919189',
            '', '', '907.24', '', '210861',
            '4.302550', '2848', '12', '0.318553', '1.350653',
            '7281', '3.452986', '0.124604', '45', '20.160889',
            '590', '',
        ];

        $stream = fopen('php://temp', 'r+');
        fputcsv($stream, $headers);
        foreach ($rows as $row) {
            fputcsv($stream, $row);
        }
        rewind($stream);
        $csvBody = stream_get_contents($stream);
        fclose($stream);

        // Prepend UTF-8 BOM exactly like Meta Ads Manager exports
        return "\xEF\xBB\xBF" . $csvBody;
    }

    public function test_uploading_valid_27_column_meta_csv_persists_exact_totals_currency_and_active_vs_all_toggle(): void
    {
        $csvContent = $this->buildSample28CampaignMetaCsv('2026-11-01', '2026-11-30');
        $file = UploadedFile::fake()->createWithContent('meta-campaigns-nov-2026.csv', $csvContent);

        $uploadRes = $this->actingAs($this->admin)->postJson(route('kpi.ad-metrics.upload-csv'), [
            'csv_file' => $file,
            'workspace' => 'salon',
            'region' => 'qa',
            'branch' => 'both',
        ]);

        $uploadRes->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('currency', 'USD')
            ->assertJsonPath('local_currency', 'QAR')
            ->assertJsonPath('fx_rate_to_local', 3.64)
            ->assertJsonPath('period_start', '2026-11-01')
            ->assertJsonPath('period_end', '2026-11-30')
            ->assertJsonPath('period_label', '01 Nov 2026 – 30 Nov 2026')
            ->assertJsonPath('total_count', 28)
            ->assertJsonPath('active_count', 4)
            ->assertJsonPath('summary.spend_account', 907.24)
            ->assertJsonPath('summary.spend_qar', 3302.35)
            ->assertJsonPath('summary.impressions', 210861)
            ->assertJsonPath('summary.reach', 83925)
            ->assertJsonPath('summary.frequency', 2.51)
            ->assertJsonPath('summary.cpm', 4.3)
            ->assertJsonPath('summary.link_clicks', 2848)
            ->assertJsonPath('summary.ctr', 1.35)
            ->assertJsonPath('summary.cpc', 0.32)
            ->assertJsonPath('summary.clicks_all', 7281)
            ->assertJsonPath('summary.ctr_all', 3.45)
            ->assertJsonPath('summary.cpc_all', 0.12)
            ->assertJsonPath('summary.results_count', 987)
            ->assertJsonPath('summary.cost_per_result', 0.92)
            ->assertJsonPath('summary.click_to_result_cvr', 34.66)
            ->assertJsonPath('summary.primary_result_label', 'Messaging Conversations');

        // Exactly 28 campaign rows persisted (blank summary footer skipped!)
        $this->assertSame(28, AdCampaignMetric::count());
        $this->assertSame(1, AdMetricImportLog::where('source', 'meta_csv')->count());

        // Inspect special field parsing on rows 1 & 2
        $frizzy = AdCampaignMetric::where('campaign_name', 'Frizzy, dry, ads')->firstOrFail();
        $this->assertSame('active', $frizzy->delivery_status);
        $this->assertSame('7-day click or 1-day view', $frizzy->attribution_setting);
        $this->assertSame('actions:onsite_conversion.messaging_conversation_started_7d', $frizzy->result_indicator);
        $this->assertSame('Messaging Conversations', $frizzy->humanResultIndicator());
        $this->assertSame('10', $frizzy->ad_set_budget);
        $this->assertSame('Daily', $frizzy->ad_set_budget_type);
        $this->assertSame('$10/Daily', $frizzy->formattedBudget());
        $this->assertSame('Ongoing', $frizzy->ends_at_label);
        $this->assertSame(12, $frizzy->shop_clicks);
        $this->assertSame(45, $frizzy->landing_page_views);
        $this->assertSame(410, $frizzy->results_initial);

        $sixServices = AdCampaignMetric::where('campaign_name', '6 Services 99 QAR')->firstOrFail();
        $this->assertSame('Using ad set budget', $sixServices->ad_set_budget);
        $this->assertNull($sixServices->ad_set_budget_type); // "0" normalized cleanly to null -> "—"
        $this->assertNull($sixServices->ends_at_label); // "1970-01-01" normalized cleanly to null -> "—"
        $this->assertNull($sixServices->shop_clicks); // "" normalized cleanly to null -> "—"
        $this->assertNull($sixServices->landing_page_views); // "-" normalized cleanly to null -> "—"
        $this->assertNull($sixServices->results_initial);

        // 1. Default view (/kpis/ads?tab=metrics) hides the 24 zero-spend inactive campaigns and shows the 4 active/with-spend rows
        $defaultView = $this->actingAs($this->admin)
            ->get(route('kpi.ads.index', ['tab' => 'metrics']))
            ->assertOk();

        $defaultView->assertSee('01 Nov 2026 – 30 Nov 2026')
            ->assertSee('$907.24')
            ->assertSee('3,302.35 QAR @ 3.64')
            ->assertSee('210,861')
            ->assertSee('83,925')
            ->assertSee('2.51')
            ->assertSee('2,848')
            ->assertSee('1.35%')
            ->assertSee('$0.32')
            ->assertSee('7,281')
            ->assertSee('3.45%')
            ->assertSee('$0.12')
            ->assertSee('987')
            ->assertSee('$0.92')
            ->assertSee('34.66%')
            ->assertSee('Messaging Conversations')
            ->assertSee('Active / With Spend (4)')
            ->assertSee('Show All Campaigns (28)')
            ->assertSee('Frizzy, dry, ads')
            ->assertSee('6 Services 99 QAR')
            ->assertSee('Hair Color Offer Nov')
            ->assertSee('7 Services 99 QAR')
            ->assertSee('Totals / Blended')
            ->assertDontSee('Legacy Inactive Campaign 01')
            ->assertDontSee('Legacy Inactive Campaign 24');

        // 2. Toggle view (?show_all=1) displays all 28 campaigns including the 24 inactive rows
        $allView = $this->actingAs($this->admin)
            ->get(route('kpi.ads.index', ['tab' => 'metrics', 'show_all' => 1]))
            ->assertOk();

        $allView->assertSee('Frizzy, dry, ads')
            ->assertSee('Legacy Inactive Campaign 01')
            ->assertSee('Legacy Inactive Campaign 24')
            ->assertSee('28 campaigns shown');

        // 3. Re-uploading CSV for the exact same date range replaces that snapshot cleanly (no duplicates!)
        $reuploadFile = UploadedFile::fake()->createWithContent('meta-nov-reupload.csv', $csvContent);
        $this->actingAs($this->admin)->postJson(route('kpi.ad-metrics.upload-csv'), [
            'csv_file' => $reuploadFile,
            'workspace' => 'salon',
            'region' => 'qa',
        ])->assertOk()->assertJsonPath('total_count', 28);

        $this->assertSame(28, AdCampaignMetric::count());
        $this->assertSame(1, AdMetricImportLog::where('source', 'meta_csv')->count());

        // 4. Uploading a DIFFERENT date range in QAR creates a second selectable snapshot with currency=QAR & fx=1.0
        $octCsv = implode("\n", [
            'Reporting starts,Reporting ends,Campaign name,Campaign delivery,Amount spent (QAR),Impressions,Reach,Results,Result indicator,Link clicks,Clicks (all)',
            '2026-10-01,2026-10-31,October Keratin Promo,active,1250.50,50000,25000,120,actions:onsite_conversion.messaging_conversation_started_7d,900,1800',
        ]);
        $octRes = $this->actingAs($this->admin)->postJson(route('kpi.ad-metrics.upload-csv'), [
            'csv_file' => UploadedFile::fake()->createWithContent('oct-qar.csv', $octCsv),
            'workspace' => 'salon',
            'region' => 'qa',
        ]);
        $octRes->assertOk()
            ->assertJsonPath('currency', 'QAR')
            ->assertJsonPath('fx_rate_to_local', 1)
            ->assertJsonPath('period_label', '01 Oct 2026 – 31 Oct 2026')
            ->assertJsonPath('summary.spend_account', 1250.5)
            ->assertJsonPath('summary.spend_qar', 1250.5);

        $octSnapshotKey = $octRes->json('snapshot_key');

        // Switching to the October snapshot via ?snapshot= displays October QAR metrics and snapshot switcher dropdown
        $octPage = $this->actingAs($this->admin)
            ->get(route('kpi.ads.index', ['tab' => 'metrics', 'snapshot' => $octSnapshotKey]))
            ->assertOk();

        $octPage->assertSee('id="adSnapshotSwitcher"', false)
            ->assertSee('01 Nov 2026 – 30 Nov 2026')
            ->assertSee('01 Oct 2026 – 31 Oct 2026')
            ->assertSee('October Keratin Promo')
            ->assertSee('1,250.50')
            ->assertDontSee('Frizzy, dry, ads');

        // 5. Ads Analytics automatically aligns to the newest snapshot (Nov: 3,302.35 QAR) without double-counting Oct!
        $analyticsRes = $this->actingAs($this->admin)
            ->get(route('kpi.ads.index', ['tab' => 'analytics']))
            ->assertOk();
        $fin = $analyticsRes->viewData('analyticsFinancials');
        $this->assertEquals(3302.35, round((float) $fin['ad_spend_qar'], 2));
    }

    public function test_invalid_files_and_missing_required_columns_return_clean_validation_errors(): void
    {
        // 1. Non-CSV image upload rejected with 422 JSON
        $pngFile = UploadedFile::fake()->image('not-a-csv.png', 400, 300);
        $this->actingAs($this->admin)
            ->postJson(route('kpi.ad-metrics.upload-csv'), [
                'csv_file' => $pngFile,
                'workspace' => 'salon',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['csv_file']);

        // 2. Binary PNG masquerading as .csv rejected with 422
        $fakeCsv = UploadedFile::fake()->createWithContent('fake.csv', "\x89PNG\r\n\x1a\nBinaryImageData");
        $this->actingAs($this->admin)
            ->postJson(route('kpi.ad-metrics.upload-csv'), [
                'csv_file' => $fakeCsv,
                'workspace' => 'salon',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['csv_file']);

        // 3. Empty CSV file rejected with 422
        $emptyCsv = UploadedFile::fake()->createWithContent('empty.csv', "   \n  ");
        $this->actingAs($this->admin)
            ->postJson(route('kpi.ad-metrics.upload-csv'), [
                'csv_file' => $emptyCsv,
                'workspace' => 'salon',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['csv_file']);

        // 4. CSV missing required columns (Amount spent & Impressions) returns clear 422 error
        $wrongHeadersCsv = UploadedFile::fake()->createWithContent(
            'wrong-export.csv',
            "Campaign name,Clicks (all),Reach\nPromo A,120,5000\n"
        );
        $missingColRes = $this->actingAs($this->admin)
            ->postJson(route('kpi.ad-metrics.upload-csv'), [
                'csv_file' => $wrongHeadersCsv,
                'workspace' => 'salon',
            ]);
        $missingColRes->assertStatus(422)
            ->assertJsonValidationErrors(['csv_file']);
        $this->assertStringContainsString('Amount spent', (string) $missingColRes->json('errors.csv_file.0'));
        $this->assertStringContainsString('Impressions', (string) $missingColRes->json('errors.csv_file.0'));

        // 5. Standard HTML form POST with invalid CSV redirects cleanly with validation errors (never 500)
        $wrongHeadersForm = UploadedFile::fake()->createWithContent(
            'bad-form.csv',
            "Column A,Column B,Column C\n1,2,3\n"
        );
        $this->actingAs($this->admin)
            ->from(route('kpi.ads.index', ['tab' => 'metrics']))
            ->post(route('kpi.ad-metrics.upload-csv'), [
                'csv_file' => $wrongHeadersForm,
                'workspace' => 'salon',
            ])
            ->assertRedirect(route('kpi.ads.index', ['tab' => 'metrics']))
            ->assertSessionHasErrors(['csv_file']);

        // Database remains untouched after all invalid uploads
        $this->assertSame(0, AdCampaignMetric::count());

        // 6. Unauthorized non-editor user receives 403
        $staffUser = User::factory()->create([
            'name' => 'Salon Stylist',
            'email' => 'stylist.csv@laleen.qa',
            'role' => 'salon_staff',
            'permissions' => User::defaultPermissionsForRole('salon_staff'),
            'is_active' => true,
        ]);
        $validCsv = UploadedFile::fake()->createWithContent(
            'valid.csv',
            "Campaign name,Amount spent (USD),Impressions\nTest,10,1000\n"
        );
        $this->actingAs($staffUser)
            ->postJson(route('kpi.ad-metrics.upload-csv'), [
                'csv_file' => $validCsv,
                'workspace' => 'salon',
            ])
            ->assertStatus(403);
    }
}
