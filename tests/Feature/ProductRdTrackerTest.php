<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\ProductRdItem;
use App\Models\ProductRdSample;
use App\Models\ProductRdSupplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ProductRdTrackerTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create([
            'name'      => 'Super Admin',
            'email'     => 'afnanakbarghulam@gmail.com',
            'role'      => 'admin',
            'is_active' => true,
        ]);
    }

    public function test_flat_tables_render_exact_six_regional_rows_and_six_supplier_sample_rows_without_kpi_cards_or_drawers(): void
    {
        $this->assertSame(2, ProductRdSupplier::count());
        $this->assertSame(3, ProductRdItem::count());
        $this->assertSame(6, ProductRdSample::count());

        $response = $this->actingAs($this->admin)->get(route('products.rd.index'));
        $response->assertOk();

        // Clean header & flat section headings
        $response->assertSee('Products Catalog');
        $response->assertSee('R&D & Sourcing');
        $response->assertSee('+ Add Row');
        $response->assertSee('+ Add Supplier');
        $response->assertSee('1. Regional SKU & Packaging Baseline');
        $response->assertSee('2. Supplier Sample Evaluation (Fist Industries & Glen)');
        $response->assertSee('Outer Box');
        $response->assertSee('Thank You Card');

        // Zero KPI summary cards & zero slide-over drawers
        $response->assertDontSee('Pending Samples');
        $response->assertDontSee('Formulas Approved');
        $response->assertDontSee('Qatar Readiness');
        $response->assertDontSee('Pakistan Readiness');
        $response->assertDontSee('rdBattlecardDrawer');
        $response->assertDontSee('Compare & Score');

        // Verify exact 6 regional rows and order via view data
        /** @var array<int, array<string, mixed>> $regionalRows */
        $regionalRows = $response->viewData('regionalRows');
        $this->assertCount(6, $regionalRows);

        $expectedRegional = [
            ['product' => 'Shampoo',   'market_label' => 'Qatar',    'volume' => '400 ml', 'bottle_status_label' => 'Finalized', 'sticker_status_label' => 'Ready for Die-Line', 'is_sticker_blocked' => false],
            ['product' => 'Shampoo',   'market_label' => 'Pakistan', 'volume' => '200 ml', 'bottle_status_label' => 'Finalized', 'sticker_status_label' => 'Ready for Die-Line', 'is_sticker_blocked' => false],
            ['product' => 'Hair Oil',  'market_label' => 'Pakistan', 'volume' => '50 ml',  'bottle_status_label' => 'Finalized', 'sticker_status_label' => 'Ready for Die-Line', 'is_sticker_blocked' => false],
            ['product' => 'Hair Oil',  'market_label' => 'Qatar',    'volume' => '150 ml', 'bottle_status_label' => 'Pending',   'sticker_status_label' => 'Blocked by Bottle',  'is_sticker_blocked' => true],
            ['product' => 'Hair Mask', 'market_label' => 'Qatar',    'volume' => '500 ml', 'bottle_status_label' => 'Pending',   'sticker_status_label' => 'Blocked by Bottle',  'is_sticker_blocked' => true],
            ['product' => 'Hair Mask', 'market_label' => 'Pakistan', 'volume' => '500 ml', 'bottle_status_label' => 'Pending',   'sticker_status_label' => 'Blocked by Bottle',  'is_sticker_blocked' => true],
        ];

        foreach ($expectedRegional as $idx => $exp) {
            $this->assertSame($exp['product'], $regionalRows[$idx]['product']);
            $this->assertSame($exp['market_label'], $regionalRows[$idx]['market_label']);
            $this->assertSame($exp['volume'], $regionalRows[$idx]['volume']);
            $this->assertSame($exp['bottle_status_label'], $regionalRows[$idx]['bottle_status_label']);
            $this->assertSame($exp['sticker_status_label'], $regionalRows[$idx]['sticker_status_label']);
            $this->assertSame($exp['is_sticker_blocked'], $regionalRows[$idx]['is_sticker_blocked']);
            $this->assertSame('pending', $regionalRows[$idx]['outer_box_status']);
            $this->assertSame('Pending', $regionalRows[$idx]['outer_box_status_label']);
            $this->assertSame('pending', $regionalRows[$idx]['thank_you_card_status']);
            $this->assertSame('Pending', $regionalRows[$idx]['thank_you_card_status_label']);
            $this->assertFalse($regionalRows[$idx]['designs']['sticker']['has_design']);
            $this->assertFalse($regionalRows[$idx]['designs']['thank_you_card']['has_design']);
        }

        // Verify exact 6 sample rows across Hair Mask, Hair Oil, Shampoo x Fist Industries, Glen
        /** @var array<int, array<string, mixed>> $sampleRows */
        $sampleRows = $response->viewData('sampleRows');
        $this->assertCount(6, $sampleRows);

        $response->assertSee('Ready for Die-Line');
        $response->assertSee('Blocked by Bottle');
        $response->assertSee('Waiting Sample');
    }

    public function test_inline_bottle_and_sticker_dependency_rule_and_volume_updates_persist_cleanly(): void
    {
        $hairOil = ProductRdItem::where('slug', 'hair-oil')->firstOrFail();

        // 1. While Qatar bottle is Pending, sticker status remains locked to Blocked by Bottle even if submitted
        $lockedRes = $this->actingAs($this->admin)->patchJson(
            route('products.rd.items.packaging-status', $hairOil),
            [
                'market'         => 'qatar',
                'sticker_status' => 'in_design',
            ]
        );
        $lockedRes->assertOk()
            ->assertJsonPath('row.bottle_status', 'pending')
            ->assertJsonPath('row.sticker_status', 'blocked_by_bottle')
            ->assertJsonPath('row.sticker_status_label', 'Blocked by Bottle')
            ->assertJsonPath('row.is_sticker_blocked', true);

        // 2. Changing Bottle Status from Pending -> Finalized automatically unlocks Sticker Status -> Ready for Die-Line
        $unlockRes = $this->actingAs($this->admin)->patchJson(
            route('products.rd.items.packaging-status', $hairOil),
            [
                'market'        => 'qatar',
                'bottle_status' => 'finalized',
            ]
        );
        $unlockRes->assertOk()
            ->assertJsonPath('row.bottle_status', 'finalized')
            ->assertJsonPath('row.bottle_status_label', 'Finalized')
            ->assertJsonPath('row.sticker_status', 'ready_for_dieline')
            ->assertJsonPath('row.sticker_status_label', 'Ready for Die-Line')
            ->assertJsonPath('row.is_sticker_blocked', false);

        // 3. Inline edit of Sticker Status -> In Design -> Finalized + Volume edit persists cleanly
        $this->actingAs($this->admin)->patchJson(
            route('products.rd.items.packaging-status', $hairOil),
            [
                'market'         => 'qatar',
                'volume'         => '175 ml',
                'sticker_status' => 'in_design',
            ]
        )->assertOk()
            ->assertJsonPath('row.volume', '175 ml')
            ->assertJsonPath('row.sticker_status', 'in_design')
            ->assertJsonPath('row.sticker_status_label', 'In Design');

        $this->actingAs($this->admin)->patchJson(
            route('products.rd.items.packaging-status', $hairOil),
            [
                'market'         => 'qatar',
                'sticker_status' => 'finalized',
            ]
        )->assertOk()
            ->assertJsonPath('row.sticker_status', 'finalized')
            ->assertJsonPath('row.sticker_status_label', 'Finalized');

        $freshOil = $hairOil->fresh();
        $this->assertSame('175 ml', $freshOil->qatar_bottle_size);
        $this->assertSame('finalized', $freshOil->qatar_bottle_status);
        $this->assertSame('finalized', $freshOil->qatar_sticker_status);

        // 4. Reverting Bottle Status to Pending re-locks Sticker Status -> Blocked by Bottle
        $this->actingAs($this->admin)->patchJson(
            route('products.rd.items.packaging-status', $hairOil),
            [
                'market'        => 'qatar',
                'bottle_status' => 'pending',
            ]
        )->assertOk()
            ->assertJsonPath('row.bottle_status', 'pending')
            ->assertJsonPath('row.sticker_status', 'blocked_by_bottle')
            ->assertJsonPath('row.is_sticker_blocked', true);
    }

    public function test_inline_supplier_sample_evaluation_criteria_and_verdict_persist_without_affecting_retail_inventory(): void
    {
        $retailProduct = Product::create([
            'name'                => 'Laleen Keratin Serum',
            'sku'                 => 'LAL-SER-01',
            'price'               => 120.00,
            'stock_quantity'      => 9,
            'low_stock_threshold' => 3,
        ]);

        $shampoo = ProductRdItem::where('slug', 'shampoo')->firstOrFail();
        $fist = ProductRdSupplier::where('name', 'Fist Industries')->firstOrFail();
        $glen = ProductRdSupplier::where('name', 'Glen')->firstOrFail();

        $fistSample = ProductRdSample::where('product_rd_item_id', $shampoo->id)
            ->where('product_rd_supplier_id', $fist->id)
            ->firstOrFail();

        $glenSample = ProductRdSample::where('product_rd_item_id', $shampoo->id)
            ->where('product_rd_supplier_id', $glen->id)
            ->firstOrFail();

        // Verify HTML renders ONLY —, 1, and 5 option choices (zero 2, 3, or 4 options)
        $rdPage = $this->actingAs($this->admin)->get(route('products.rd.index'));
        $rdPage->assertOk();
        $rdPage->assertSee('<option value="1"', false);
        $rdPage->assertSee('<option value="5"', false);
        $rdPage->assertDontSee('<option value="2"', false);
        $rdPage->assertDontSee('<option value="3"', false);
        $rdPage->assertDontSee('<option value="4"', false);

        // Middle values (2, 3, 4) are strictly rejected with 422
        foreach ([2, 3, 4] as $invalidMiddleScore) {
            $this->actingAs($this->admin)->patchJson(
                route('products.rd.samples.update', $fistSample),
                ['score_smell' => $invalidMiddleScore]
            )->assertStatus(422)->assertJsonValidationErrors(['score_smell']);

            $this->actingAs($this->admin)->patchJson(
                route('products.rd.samples.update', $fistSample),
                ['score_texture' => $invalidMiddleScore]
            )->assertStatus(422)->assertJsonValidationErrors(['score_texture']);

            $this->actingAs($this->admin)->patchJson(
                route('products.rd.samples.update', $fistSample),
                ['score_results' => $invalidMiddleScore]
            )->assertStatus(422)->assertJsonValidationErrors(['score_results']);

            $this->actingAs($this->admin)->patchJson(
                route('products.rd.samples.update', $fistSample),
                ['score_concept_clear' => $invalidMiddleScore]
            )->assertStatus(422)->assertJsonValidationErrors(['score_concept_clear']);

            $this->actingAs($this->admin)->patchJson(
                route('products.rd.samples.update', $fistSample),
                ['score_cost' => $invalidMiddleScore]
            )->assertStatus(422)->assertJsonValidationErrors(['score_cost']);
        }

        // Update Fist Industries sample with valid 1 / 5 scores + Verdict: Selected
        $resFist = $this->actingAs($this->admin)->patchJson(
            route('products.rd.samples.update', $fistSample),
            [
                'status'              => 'testing',
                'score_smell'         => 5,
                'cost'                => '5',
                'score_texture'       => 5,
                'score_results'       => 5,
                'score_concept_clear' => 1,
                'verdict'             => 'selected',
            ]
        );

        $resFist->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('sample.status', 'testing')
            ->assertJsonPath('sample.score_smell', 5)
            ->assertJsonPath('sample.score_cost', 5)
            ->assertJsonPath('sample.cost_display', '5')
            ->assertJsonPath('sample.score_texture', 5)
            ->assertJsonPath('sample.score_results', 5)
            ->assertJsonPath('sample.score_concept_clear', 1)
            ->assertJsonPath('sample.verdict', 'selected')
            ->assertJsonPath('sample.average_score', 4.2);

        $this->assertSame($fist->id, (int) $shampoo->fresh()->winning_supplier_id);

        // Update Glen sample with valid 1 / 5 scores + short text quote for Cost + Revision Needed + Verdict: Rejected
        $resGlen = $this->actingAs($this->admin)->patchJson(
            route('products.rd.samples.update', $glenSample),
            [
                'status'              => 'revision_needed',
                'score_smell'         => 1,
                'cost'                => '16.50 QAR',
                'score_texture'       => 1,
                'score_results'       => 5,
                'score_concept_clear' => 1,
                'verdict'             => 'rejected',
            ]
        );

        $resGlen->assertOk()
            ->assertJsonPath('sample.status', 'revision_needed')
            ->assertJsonPath('sample.status_label', 'Revision Needed')
            ->assertJsonPath('sample.cost_display', '16.50 QAR')
            ->assertJsonPath('sample.verdict', 'rejected');

        // Confirm Retail Products Catalog remains untouched
        $catalogPage = $this->actingAs($this->admin)->get(route('products.index'));
        $catalogPage->assertOk()
            ->assertSee('Retail Products')
            ->assertSee('Laleen Keratin Serum')
            ->assertSee('9 in stock');
        $this->assertSame(9, $retailProduct->fresh()->stock_quantity);
    }

    public function test_per_row_deletion_on_regional_and_sample_tables_preserves_sibling_rows_and_never_reseeds_on_reload(): void
    {
        $hairMask = ProductRdItem::where('slug', 'hair-mask')->firstOrFail();
        $glen = ProductRdSupplier::where('name', 'Glen')->firstOrFail();

        // 1. Delete Hair Mask · Pakistan row in Table 1 -> Hair Mask · Qatar remains intact
        $delRegRes = $this->actingAs($this->admin)->deleteJson(
            route('products.rd.items.regional.destroy', ['item' => $hairMask->id, 'market' => 'pakistan'])
        );
        $delRegRes->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('item_id', $hairMask->id)
            ->assertJsonPath('market', 'pakistan');

        $this->assertTrue($hairMask->fresh()->qatar_enabled);
        $this->assertFalse($hairMask->fresh()->pakistan_enabled);

        // 2. Delete Hair Mask · Glen row in Table 2 -> only that sample row is deleted
        $maskGlenSample = ProductRdSample::where('product_rd_item_id', $hairMask->id)
            ->where('product_rd_supplier_id', $glen->id)
            ->firstOrFail();

        $delSampleRes = $this->actingAs($this->admin)->deleteJson(
            route('products.rd.samples.destroy', $maskGlenSample)
        );
        $delSampleRes->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('supplier_heading', 'Fist Industries & Glen');

        $this->assertDatabaseMissing('product_rd_samples', ['id' => $maskGlenSample->id]);
        $this->assertSame(5, ProductRdSample::count());

        // 3. Reload GET /products/rd-sourcing and confirm neither deleted row resurrects
        $reload = $this->actingAs($this->admin)->get(route('products.rd.index'));
        $reload->assertOk();

        /** @var array<int, array<string, mixed>> $regionalRows */
        $regionalRows = $reload->viewData('regionalRows');
        $this->assertCount(5, $regionalRows);
        $this->assertNotEmpty(
            array_filter($regionalRows, fn ($r) => $r['product'] === 'Hair Mask' && $r['market'] === 'qatar')
        );
        $this->assertEmpty(
            array_filter($regionalRows, fn ($r) => $r['product'] === 'Hair Mask' && $r['market'] === 'pakistan')
        );

        /** @var array<int, array<string, mixed>> $sampleRows */
        $sampleRows = $reload->viewData('sampleRows');
        $this->assertCount(5, $sampleRows);
        $this->assertEmpty(
            array_filter($sampleRows, fn ($s) => $s['product'] === 'Hair Mask' && $s['supplier'] === 'Glen')
        );
        $this->assertNotEmpty(
            array_filter($sampleRows, fn ($s) => $s['product'] === 'Hair Mask' && $s['supplier'] === 'Fist Industries')
        );

        // 4. Delete remaining Glen sample rows -> Section 2 heading dynamically updates to only Fist Industries
        foreach (ProductRdSample::where('product_rd_supplier_id', $glen->id)->get() as $remGlenSample) {
            $this->actingAs($this->admin)
                ->deleteJson(route('products.rd.samples.destroy', $remGlenSample))
                ->assertOk();
        }

        $afterAllGlenDeleted = $this->actingAs($this->admin)->get(route('products.rd.index'));
        $afterAllGlenDeleted->assertOk()
            ->assertSee('2. Supplier Sample Evaluation (Fist Industries)')
            ->assertDontSee('Fist Industries & Glen');
        $this->assertSame(3, ProductRdSample::count());
    }

    public function test_editor_can_upload_png_and_pdf_replace_preview_download_and_enforce_permissions_and_cleanup(): void
    {
        Storage::fake('local');

        $shampoo = ProductRdItem::where('slug', 'shampoo')->firstOrFail();

        $editor = User::factory()->create([
            'name'        => 'Products Editor',
            'email'       => 'products.editor@laleen.qa',
            'role'        => 'ops_lead',
            'is_active'   => true,
            'permissions' => ['products' => 'edit'],
        ]);

        $viewer = User::factory()->create([
            'name'        => 'Products Viewer',
            'email'       => 'products.viewer@laleen.qa',
            'role'        => 'agent',
            'is_active'   => true,
            'permissions' => ['products' => 'view'],
        ]);

        $noAccess = User::factory()->create([
            'name'        => 'No Products Access',
            'email'       => 'no.products@laleen.qa',
            'role'        => 'legal_team',
            'is_active'   => true,
            'permissions' => ['products' => 'none', 'legal_tasks' => 'edit'],
        ]);

        // 1. Upload PNG sticker design to Shampoo · Qatar
        $pngFile = UploadedFile::fake()->image('shampoo-qatar-400ml.png', 240, 240);
        $pngUploadRes = $this->actingAs($editor)->postJson(
            route('products.rd.items.sticker-design.upload', ['item' => $shampoo->id, 'market' => 'qatar']),
            ['sticker_design' => $pngFile]
        );

        $pngUploadRes->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('sticker_design_name', 'shampoo-qatar-400ml.png')
            ->assertJsonPath('sticker_design_mime', 'image/png')
            ->assertJsonPath('is_image', true);
        $this->assertNotEmpty($pngUploadRes->json('preview_url'));
        $this->assertNotEmpty($pngUploadRes->json('download_url'));

        $shampoo->refresh();
        $firstQatarPath = $shampoo->qatar_sticker_design_path;
        $this->assertNotNull($firstQatarPath);
        $this->assertStringStartsWith('rd-packaging-designs/sticker/', $firstQatarPath);
        $this->assertSame('shampoo-qatar-400ml.png', $shampoo->qatar_sticker_design_name);
        $this->assertSame('image/png', $shampoo->qatar_sticker_design_mime);
        $this->assertNotNull($shampoo->qatar_sticker_design_uploaded_at);
        Storage::disk('local')->assertExists($firstQatarPath);

        // 2. Upload PDF sticker design to Shampoo · Pakistan (sibling market stays independent)
        $pdfFile = UploadedFile::fake()->createWithContent(
            'shampoo-pakistan-200ml.pdf',
            "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF"
        );
        $pdfUploadRes = $this->actingAs($editor)->postJson(
            route('products.rd.items.sticker-design.upload', ['item' => $shampoo->id, 'market' => 'pakistan']),
            ['sticker_design' => $pdfFile]
        );

        $pdfUploadRes->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('sticker_design_name', 'shampoo-pakistan-200ml.pdf')
            ->assertJsonPath('sticker_design_mime', 'application/pdf')
            ->assertJsonPath('is_image', false);

        $shampoo->refresh();
        $pakistanPdfPath = $shampoo->pakistan_sticker_design_path;
        $this->assertNotNull($pakistanPdfPath);
        $this->assertStringStartsWith('rd-packaging-designs/sticker/', $pakistanPdfPath);
        Storage::disk('local')->assertExists($pakistanPdfPath);
        Storage::disk('local')->assertExists($firstQatarPath);

        // 3. Replace Shampoo · Qatar file -> old PNG is deleted from storage and new PNG persists
        $replacementPng = UploadedFile::fake()->image('shampoo-qatar-v2.png', 300, 300);
        $replaceRes = $this->actingAs($editor)->postJson(
            route('products.rd.items.sticker-design.upload', ['item' => $shampoo->id, 'market' => 'qatar']),
            ['sticker_design' => $replacementPng]
        );

        $replaceRes->assertOk()
            ->assertJsonPath('sticker_design_name', 'shampoo-qatar-v2.png')
            ->assertJsonPath('is_image', true);

        $shampoo->refresh();
        $secondQatarPath = $shampoo->qatar_sticker_design_path;
        $this->assertNotSame($firstQatarPath, $secondQatarPath);
        Storage::disk('local')->assertMissing($firstQatarPath);
        Storage::disk('local')->assertExists($secondQatarPath);
        Storage::disk('local')->assertExists($pakistanPdfPath);

        // 4. Permissions & Preview / Download streaming
        // View-only user can view the page (sees chips & muted '—', zero Upload buttons in table), preview inline, and download
        $viewerPage = $this->actingAs($viewer)->get(route('products.rd.index'))->assertOk();
        $viewerPage->assertSee('shampoo-qatar-v2.png')
            ->assertSee('shampoo-pakistan-200ml.pdf')
            ->assertSee('rdDesignPreviewModal');

        $viewerHtml = (string) $viewerPage->getContent();
        $this->assertSame(1, preg_match('/<table[^>]*id="rdRegionalTable".*?<\/table>/s', $viewerHtml, $tableMatch));
        $regionalTableHtml = $tableMatch[0];
        $this->assertStringNotContainsString('data-design-trigger-upload', $regionalTableHtml);
        $this->assertStringNotContainsString('data-design-file-input', $regionalTableHtml);
        $this->assertStringContainsString('&mdash;', $regionalTableHtml);

        $previewRes = $this->actingAs($viewer)->get(
            route('products.rd.items.sticker-design.show', ['item' => $shampoo->id, 'market' => 'qatar'])
        );
        $previewRes->assertOk();
        $this->assertStringContainsString('inline', (string) $previewRes->headers->get('Content-Disposition'));
        $this->assertSame('image/png', $previewRes->headers->get('Content-Type'));

        $downloadRes = $this->actingAs($viewer)->get(
            route('products.rd.items.sticker-design.show', ['item' => $shampoo->id, 'market' => 'pakistan', 'download' => 1])
        );
        $downloadRes->assertOk();
        $this->assertStringContainsString('attachment', (string) $downloadRes->headers->get('Content-Disposition'));
        $this->assertStringContainsString('shampoo-pakistan-200ml.pdf', (string) $downloadRes->headers->get('Content-Disposition'));

        // View-only user cannot upload or delete
        $this->actingAs($viewer)->postJson(
            route('products.rd.items.sticker-design.upload', ['item' => $shampoo->id, 'market' => 'qatar']),
            ['sticker_design' => UploadedFile::fake()->image('blocked.png')]
        )->assertForbidden();

        $this->actingAs($viewer)->deleteJson(
            route('products.rd.items.sticker-design.destroy', ['item' => $shampoo->id, 'market' => 'qatar'])
        )->assertForbidden();

        // Unauthorized user (products=none) gets 403 on preview, download, upload, and delete
        $this->actingAs($noAccess)->get(
            route('products.rd.items.sticker-design.show', ['item' => $shampoo->id, 'market' => 'qatar'])
        )->assertForbidden();
        $this->actingAs($noAccess)->get(
            route('products.rd.items.sticker-design.show', ['item' => $shampoo->id, 'market' => 'qatar', 'download' => 1])
        )->assertForbidden();
        $this->actingAs($noAccess)->postJson(
            route('products.rd.items.sticker-design.upload', ['item' => $shampoo->id, 'market' => 'qatar']),
            ['sticker_design' => UploadedFile::fake()->image('blocked2.png')]
        )->assertForbidden();

        // Guest redirects to login
        auth()->logout();
        $this->get(
            route('products.rd.items.sticker-design.show', ['item' => $shampoo->id, 'market' => 'qatar'])
        )->assertRedirect('/login');

        // 5. Invalid file types (.exe, .txt) rejected with 422
        $exeFile = UploadedFile::fake()->createWithContent('malware.exe', 'MZ-fake-executable');
        $this->actingAs($editor)->postJson(
            route('products.rd.items.sticker-design.upload', ['item' => $shampoo->id, 'market' => 'qatar']),
            ['sticker_design' => $exeFile]
        )->assertStatus(422)->assertJsonValidationErrors(['sticker_design']);

        $txtFile = UploadedFile::fake()->createWithContent('notes.txt', 'plain text file');
        $this->actingAs($editor)->postJson(
            route('products.rd.items.sticker-design.upload', ['item' => $shampoo->id, 'market' => 'qatar']),
            ['sticker_design' => $txtFile]
        )->assertStatus(422)->assertJsonValidationErrors(['sticker_design']);

        // 6. Remove sticker design deletes stored file and nulls all 4 columns cleanly
        $this->actingAs($editor)->deleteJson(
            route('products.rd.items.sticker-design.destroy', ['item' => $shampoo->id, 'market' => 'qatar'])
        )->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('row.has_sticker_design', false);

        $shampoo->refresh();
        $this->assertNull($shampoo->qatar_sticker_design_path);
        $this->assertNull($shampoo->qatar_sticker_design_name);
        $this->assertNull($shampoo->qatar_sticker_design_mime);
        $this->assertNull($shampoo->qatar_sticker_design_uploaded_at);
        Storage::disk('local')->assertMissing($secondQatarPath);
        Storage::disk('local')->assertExists($pakistanPdfPath);

        // 7. Deleting the Pakistan regional row removes its stored file cleanly
        $this->actingAs($editor)->deleteJson(
            route('products.rd.items.regional.destroy', ['item' => $shampoo->id, 'market' => 'pakistan'])
        )->assertOk();

        $shampoo->refresh();
        $this->assertFalse($shampoo->pakistan_enabled);
        $this->assertNull($shampoo->pakistan_sticker_design_path);
        Storage::disk('local')->assertMissing($pakistanPdfPath);

        // 8. + Add Row accepts optional sticker design and deleting the whole SKU item removes all stored files
        $serumPng = UploadedFile::fake()->image('keratin-serum-label.png', 200, 200);
        $storeRes = $this->actingAs($editor)->postJson(route('products.rd.items.store'), [
            'name'           => 'Keratin Glow Serum',
            'market'         => 'both',
            'volume'         => '100 ml',
            'bottle_status'  => 'finalized',
            'sticker_design' => $serumPng,
        ]);

        $storeRes->assertCreated()->assertJsonPath('ok', true);
        $serum = ProductRdItem::findOrFail($storeRes->json('item_id'));
        $qaSerumPath = $serum->qatar_sticker_design_path;
        $pkSerumPath = $serum->pakistan_sticker_design_path;
        $this->assertNotNull($qaSerumPath);
        $this->assertNotNull($pkSerumPath);
        $this->assertNotSame($qaSerumPath, $pkSerumPath);
        Storage::disk('local')->assertExists($qaSerumPath);
        Storage::disk('local')->assertExists($pkSerumPath);

        // Deleting full item removes BOTH stored files cleanly with zero orphans
        $this->actingAs($editor)->deleteJson(route('products.rd.items.destroy', $serum))->assertOk();
        Storage::disk('local')->assertMissing($qaSerumPath);
        Storage::disk('local')->assertMissing($pkSerumPath);
    }

    public function test_outer_box_status_thank_you_card_status_and_thank_you_card_design_workflow_and_cleanup(): void
    {
        Storage::fake('local');

        $shampoo = ProductRdItem::where('slug', 'shampoo')->firstOrFail();
        $hairOil = ProductRdItem::where('slug', 'hair-oil')->firstOrFail();

        $editor = User::factory()->create([
            'name'        => 'Packaging Editor',
            'email'       => 'packaging.editor@laleen.qa',
            'role'        => 'ops_lead',
            'is_active'   => true,
            'permissions' => ['products' => 'edit'],
        ]);

        $viewer = User::factory()->create([
            'name'        => 'Packaging Viewer',
            'email'       => 'packaging.viewer@laleen.qa',
            'role'        => 'agent',
            'is_active'   => true,
            'permissions' => ['products' => 'view'],
        ]);

        $noAccess = User::factory()->create([
            'name'        => 'No Packaging Access',
            'email'       => 'no.packaging@laleen.qa',
            'role'        => 'legal_team',
            'is_active'   => true,
            'permissions' => ['products' => 'none', 'legal_tasks' => 'edit'],
        ]);

        // 1. Inline Outer Box Status & Thank You Card Status persist per market independently (even when bottle is pending)
        $this->actingAs($editor)->patchJson(
            route('products.rd.items.packaging-status', $hairOil),
            [
                'market'                => 'qatar',
                'outer_box_status'      => 'in_design',
                'thank_you_card_status' => 'finalized',
            ]
        )->assertOk()
            ->assertJsonPath('row.bottle_status', 'pending')
            ->assertJsonPath('row.sticker_status', 'blocked_by_bottle')
            ->assertJsonPath('row.outer_box_status', 'in_design')
            ->assertJsonPath('row.outer_box_status_label', 'In Design')
            ->assertJsonPath('row.thank_you_card_status', 'finalized')
            ->assertJsonPath('row.thank_you_card_status_label', 'Finalized');

        $this->actingAs($editor)->patchJson(
            route('products.rd.items.packaging-status', $hairOil),
            [
                'market'                => 'pakistan',
                'outer_box_status'      => 'na',
                'thank_you_card_status' => 'ready_for_dieline',
            ]
        )->assertOk()
            ->assertJsonPath('row.outer_box_status', 'na')
            ->assertJsonPath('row.outer_box_status_label', 'N/A')
            ->assertJsonPath('row.thank_you_card_status', 'ready_for_dieline')
            ->assertJsonPath('row.thank_you_card_status_label', 'Ready for Die-Line');

        $hairOil->refresh();
        $this->assertSame('in_design', $hairOil->qatar_outer_box_status);
        $this->assertSame('finalized', $hairOil->qatar_thank_you_card_status);
        $this->assertSame('na', $hairOil->pakistan_outer_box_status);
        $this->assertSame('ready_for_dieline', $hairOil->pakistan_thank_you_card_status);

        // Invalid status rejected with 422
        $this->actingAs($editor)->patchJson(
            route('products.rd.items.packaging-status', $hairOil),
            [
                'market'                => 'qatar',
                'outer_box_status'      => 'invalid_status',
                'thank_you_card_status' => 'another_invalid',
            ]
        )->assertStatus(422)->assertJsonValidationErrors(['outer_box_status', 'thank_you_card_status']);

        // View-only user cannot PATCH status
        $this->actingAs($viewer)->patchJson(
            route('products.rd.items.packaging-status', $hairOil),
            ['market' => 'qatar', 'outer_box_status' => 'finalized']
        )->assertForbidden();

        // 2. Unified /designs/{type} upload for BOTH sticker and thank_you_card on the same row (independent assets)
        $stickerPng = UploadedFile::fake()->image('shampoo-qa-sticker.png', 220, 220);
        $this->actingAs($editor)->postJson(
            route('products.rd.items.designs.upload', ['item' => $shampoo->id, 'market' => 'qatar', 'type' => 'sticker']),
            ['file' => $stickerPng]
        )->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('type', 'sticker')
            ->assertJsonPath('name', 'shampoo-qa-sticker.png')
            ->assertJsonPath('is_image', true);

        $tyCardPng = UploadedFile::fake()->image('thank-you-qatar-v1.png', 260, 180);
        $tyUploadRes = $this->actingAs($editor)->postJson(
            route('products.rd.items.designs.upload', ['item' => $shampoo->id, 'market' => 'qatar', 'type' => 'thank_you_card']),
            ['file' => $tyCardPng]
        );
        $tyUploadRes->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('type', 'thank_you_card')
            ->assertJsonPath('label', 'Thank You Card Design')
            ->assertJsonPath('name', 'thank-you-qatar-v1.png')
            ->assertJsonPath('mime', 'image/png')
            ->assertJsonPath('is_image', true)
            ->assertJsonPath('row.designs.sticker.name', 'shampoo-qa-sticker.png')
            ->assertJsonPath('row.designs.thank_you_card.name', 'thank-you-qatar-v1.png');

        $shampoo->refresh();
        $qaStickerPath = $shampoo->qatar_sticker_design_path;
        $qaTyPathV1 = $shampoo->qatar_thank_you_card_design_path;
        $this->assertStringStartsWith('rd-packaging-designs/sticker/', (string) $qaStickerPath);
        $this->assertStringStartsWith('rd-packaging-designs/thank_you_card/', (string) $qaTyPathV1);
        $this->assertNotNull($shampoo->qatar_thank_you_card_design_uploaded_at);
        Storage::disk('local')->assertExists($qaStickerPath);
        Storage::disk('local')->assertExists($qaTyPathV1);

        // Upload PDF Thank You Card to Shampoo · Pakistan + sticker PDF to Shampoo · Pakistan
        $pkTyPdf = UploadedFile::fake()->createWithContent(
            'thank-you-pakistan.pdf',
            "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF"
        );
        $this->actingAs($editor)->postJson(
            route('products.rd.items.designs.upload', ['item' => $shampoo->id, 'market' => 'pakistan', 'type' => 'thank_you_card']),
            ['file' => $pkTyPdf]
        )->assertOk()
            ->assertJsonPath('type', 'thank_you_card')
            ->assertJsonPath('name', 'thank-you-pakistan.pdf')
            ->assertJsonPath('mime', 'application/pdf')
            ->assertJsonPath('is_image', false)
            ->assertJsonPath('is_pdf', true);

        $pkStickerPdf = UploadedFile::fake()->createWithContent(
            'sticker-pakistan.pdf',
            "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF"
        );
        $this->actingAs($editor)->postJson(
            route('products.rd.items.designs.upload', ['item' => $shampoo->id, 'market' => 'pakistan', 'type' => 'sticker']),
            ['file' => $pkStickerPdf]
        )->assertOk();

        $shampoo->refresh();
        $pkTyPath = $shampoo->pakistan_thank_you_card_design_path;
        $pkStickerPath = $shampoo->pakistan_sticker_design_path;
        Storage::disk('local')->assertExists($pkTyPath);
        Storage::disk('local')->assertExists($pkStickerPath);

        // 3. Replace Qatar Thank You Card -> deletes v1 file, keeps v2 & leaves Qatar Sticker untouched
        $tyCardV2 = UploadedFile::fake()->image('thank-you-qatar-v2.png', 320, 200);
        $this->actingAs($editor)->postJson(
            route('products.rd.items.designs.upload', ['item' => $shampoo->id, 'market' => 'qatar', 'type' => 'thank_you_card']),
            ['file' => $tyCardV2]
        )->assertOk()->assertJsonPath('name', 'thank-you-qatar-v2.png');

        $shampoo->refresh();
        $qaTyPathV2 = $shampoo->qatar_thank_you_card_design_path;
        $this->assertNotSame($qaTyPathV1, $qaTyPathV2);
        Storage::disk('local')->assertMissing($qaTyPathV1);
        Storage::disk('local')->assertExists($qaTyPathV2);
        Storage::disk('local')->assertExists($qaStickerPath);

        // 4. Preview, Download & Permissions for Thank You Card Design
        $this->actingAs($viewer)->get(
            route('products.rd.items.designs.show', ['item' => $shampoo->id, 'market' => 'qatar', 'type' => 'thank_you_card'])
        )->assertOk()->assertHeader('Content-Type', 'image/png');

        $pkDownload = $this->actingAs($viewer)->get(
            route('products.rd.items.designs.show', ['item' => $shampoo->id, 'market' => 'pakistan', 'type' => 'thank_you_card', 'download' => 1])
        );
        $pkDownload->assertOk();
        $this->assertStringContainsString('attachment', (string) $pkDownload->headers->get('Content-Disposition'));
        $this->assertStringContainsString('thank-you-pakistan.pdf', (string) $pkDownload->headers->get('Content-Disposition'));

        // View-only user blocked from upload & delete
        $this->actingAs($viewer)->postJson(
            route('products.rd.items.designs.upload', ['item' => $shampoo->id, 'market' => 'qatar', 'type' => 'thank_you_card']),
            ['file' => UploadedFile::fake()->image('blocked.png')]
        )->assertForbidden();
        $this->actingAs($viewer)->deleteJson(
            route('products.rd.items.designs.destroy', ['item' => $shampoo->id, 'market' => 'qatar', 'type' => 'thank_you_card'])
        )->assertForbidden();

        // Unauthorized user blocked from preview, download, upload, delete
        $this->actingAs($noAccess)->get(
            route('products.rd.items.designs.show', ['item' => $shampoo->id, 'market' => 'qatar', 'type' => 'thank_you_card'])
        )->assertForbidden();
        $this->actingAs($noAccess)->postJson(
            route('products.rd.items.designs.upload', ['item' => $shampoo->id, 'market' => 'qatar', 'type' => 'thank_you_card']),
            ['file' => UploadedFile::fake()->image('blocked.png')]
        )->assertForbidden();

        // Guest redirected to login
        auth()->logout();
        $this->get(
            route('products.rd.items.designs.show', ['item' => $shampoo->id, 'market' => 'qatar', 'type' => 'thank_you_card'])
        )->assertRedirect('/login');

        // 5. Invalid file types (.exe, .txt) rejected with 422 on unified endpoint
        $this->actingAs($editor)->postJson(
            route('products.rd.items.designs.upload', ['item' => $shampoo->id, 'market' => 'qatar', 'type' => 'thank_you_card']),
            ['file' => UploadedFile::fake()->createWithContent('bad.exe', 'MZ')]
        )->assertStatus(422)->assertJsonValidationErrors(['file']);

        $this->actingAs($editor)->postJson(
            route('products.rd.items.designs.upload', ['item' => $shampoo->id, 'market' => 'qatar', 'type' => 'thank_you_card']),
            ['file' => UploadedFile::fake()->createWithContent('readme.txt', 'hello')]
        )->assertStatus(422)->assertJsonValidationErrors(['file']);

        // 6. Delete Qatar Thank You Card design -> nulls all 4 columns, deletes stored file, keeps Qatar Sticker intact
        $this->actingAs($editor)->deleteJson(
            route('products.rd.items.designs.destroy', ['item' => $shampoo->id, 'market' => 'qatar', 'type' => 'thank_you_card'])
        )->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('type', 'thank_you_card')
            ->assertJsonPath('design.has_design', false)
            ->assertJsonPath('row.designs.thank_you_card.has_design', false)
            ->assertJsonPath('row.designs.sticker.has_design', true);

        $shampoo->refresh();
        $this->assertNull($shampoo->qatar_thank_you_card_design_path);
        $this->assertNull($shampoo->qatar_thank_you_card_design_name);
        $this->assertNull($shampoo->qatar_thank_you_card_design_mime);
        $this->assertNull($shampoo->qatar_thank_you_card_design_uploaded_at);
        Storage::disk('local')->assertMissing($qaTyPathV2);
        Storage::disk('local')->assertExists($qaStickerPath);

        // 7. Deleting Pakistan regional row deletes BOTH Pakistan Sticker & Thank You Card files while keeping Qatar Sticker
        $this->actingAs($editor)->deleteJson(
            route('products.rd.items.regional.destroy', ['item' => $shampoo->id, 'market' => 'pakistan'])
        )->assertOk();

        $shampoo->refresh();
        $this->assertFalse($shampoo->pakistan_enabled);
        $this->assertNull($shampoo->pakistan_sticker_design_path);
        $this->assertNull($shampoo->pakistan_thank_you_card_design_path);
        Storage::disk('local')->assertMissing($pkStickerPath);
        Storage::disk('local')->assertMissing($pkTyPath);
        Storage::disk('local')->assertExists($qaStickerPath);

        // 8. + Add Row accepts Outer Box Status, Thank You Card Status, and BOTH optional designs; deleting item cleans up all 4 files
        $newSticker = UploadedFile::fake()->image('elixir-sticker.png', 200, 200);
        $newTyCard = UploadedFile::fake()->createWithContent(
            'elixir-thankyou.pdf',
            "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF"
        );
        $storeRes = $this->actingAs($editor)->postJson(route('products.rd.items.store'), [
            'name'                  => 'Argan Silk Elixir',
            'market'                => 'both',
            'volume'                => '120 ml',
            'bottle_status'         => 'finalized',
            'outer_box_status'      => 'in_design',
            'thank_you_card_status' => 'finalized',
            'sticker_design'        => $newSticker,
            'thank_you_card_design' => $newTyCard,
        ]);

        $storeRes->assertCreated()->assertJsonPath('ok', true);
        $elixir = ProductRdItem::findOrFail($storeRes->json('item_id'));
        $this->assertSame('in_design', $elixir->qatar_outer_box_status);
        $this->assertSame('in_design', $elixir->pakistan_outer_box_status);
        $this->assertSame('finalized', $elixir->qatar_thank_you_card_status);
        $this->assertSame('finalized', $elixir->pakistan_thank_you_card_status);

        $allFourPaths = [
            $elixir->qatar_sticker_design_path,
            $elixir->pakistan_sticker_design_path,
            $elixir->qatar_thank_you_card_design_path,
            $elixir->pakistan_thank_you_card_design_path,
        ];
        $this->assertCount(4, array_unique(array_filter($allFourPaths)));
        foreach ($allFourPaths as $p) {
            Storage::disk('local')->assertExists($p);
        }

        // Delete entire SKU -> all 4 files removed with zero orphans
        $this->actingAs($editor)->deleteJson(route('products.rd.items.destroy', $elixir))->assertOk();
        foreach ($allFourPaths as $p) {
            Storage::disk('local')->assertMissing($p);
        }
    }
}
