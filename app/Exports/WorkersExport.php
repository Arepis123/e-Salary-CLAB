<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\Export;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

class WorkersExport implements Export, WithMultipleSheets
{
    protected $workers;

    /**
     * When set, the export is scoped to a single contractor: payroll rows
     * belonging to other contractors are excluded. Null means an unscoped
     * (admin) export.
     */
    protected ?string $clabNo;

    /**
     * Whether to add the Payroll Details sheet. It lists every payroll month
     * for every worker, so it is left out of the admin export: across all
     * workers it grows past the server's memory limit.
     */
    protected bool $includePayroll;

    public function __construct($workers, ?string $clabNo = null, bool $includePayroll = true)
    {
        $this->workers = $workers;
        $this->clabNo = $clabNo;
        $this->includePayroll = $includePayroll;
    }

    public function sheets(): array
    {
        $sheets = [new WorkerDetailsSheet($this->workers)];

        if ($this->includePayroll) {
            $sheets[] = new PayrollDetailsSheet($this->workers, $this->clabNo);
        }

        return $sheets;
    }
}
