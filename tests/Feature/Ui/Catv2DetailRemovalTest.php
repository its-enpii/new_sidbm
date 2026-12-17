<?php

declare(strict_types=1);

namespace Tests\Feature\Ui;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

final class Catv2DetailRemovalTest extends TestCase
{
    private string $pagesPath;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pagesPath = dirname(__DIR__, 3).'/resources/js/Pages';
    }

    // MUTASI-detail
    public function test_table_pages_do_not_use_explicit_detail_labels(): void
    {
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->pagesPath, RecursiveDirectoryIterator::SKIP_DOTS)
        );

        $violations = [];
        foreach ($files as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'vue') {
                continue;
            }

            $source = (string) file_get_contents($file->getPathname());
            if (str_contains($source, '>Detail<') && $file->getBasename() !== 'Show.vue') {
                $violations[] = str_replace($this->pagesPath.'/', '', $file->getPathname());
            }
        }

        self::assertSame([], $violations, 'Explicit Detail labels must be removed from pages.');
    }

    public function test_admin_table_rows_keep_detail_navigation(): void
    {
        foreach ([
            'Admin/Invoices/Index.vue' => '/admin/invoices/${row.row_id}',
            'Admin/Revenue/Index.vue' => '/admin/tenants/${row.row_id}',
            'Admin/Tenants/Index.vue' => '/admin/tenants/${row.row_id}',
        ] as $path => $href) {
            $source = (string) file_get_contents($this->pagesPath.'/'.$path);

            self::assertStringContainsString(':row-href="rowHref"', $source, $path.' must keep row navigation.');
            self::assertStringContainsString('const rowHref = (row) => `'.$href.'`', $source, $path.' must link to detail.');
        }
    }

    public function test_dashboard_does_not_link_loans_but_loans_index_keeps_detail_navigation(): void
    {
        $dashboardSource = (string) file_get_contents($this->pagesPath.'/Dashboard.vue');
        $loansIndexSource = (string) file_get_contents($this->pagesPath.'/Lending/Loans/Index.vue');

        self::assertStringNotContainsString('>Detail<', $dashboardSource);
        self::assertStringNotContainsString('/lending/loans/', $dashboardSource);
        self::assertStringContainsString('row.group_name', $loansIndexSource);
        self::assertStringContainsString('/lending/loans/${row.row_id}', $loansIndexSource);
    }
}
