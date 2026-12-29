<?php

namespace App\Http\Controllers;

use App\Models\DebtorInvoice;
use App\Models\Property;
use App\Models\Unit;
use App\Services\WaterBillingService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Protection;
use RuntimeException;

class WaterBillingController extends Controller
{
    public function __construct(private WaterBillingService $water) {}

    private function property(Request $request, int $id, string $permission = 'read_properties'): Property {
        abort_unless($request->user()->isAbleTo($permission), 403);
        abort_unless(WaterBillingService::installed(), 503, 'Water billing migration has not been run.');
        return Property::findOrFail($id);
    }

    public function index(Request $request) {
        abort_unless($request->user()->isAbleTo('read_properties'), 403);
        $filters = $request->validate(['q'=>'nullable|string|max:120','client'=>'nullable|integer','month'=>'nullable|date_format:Y-m']);
        $search = trim($filters['q'] ?? '');
        $month = $filters['month'] ?? now()->format('Y-m');
        $clientId = $filters['client'] ?? null;
        $properties = Property::when($request->filled('client'), fn($q) => $q->where('client_id', $request->integer('client')))
            ->when($search !== '', function ($q) use ($search) {
                $pattern = '%'.str_replace(['!','%','_'], ['!!','!%','!_'], mb_strtolower($search)).'%';
                $q->where(fn($match) => $match->whereRaw("LOWER(property_name) LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereRaw("LOWER(reference_number) LIKE ? ESCAPE '!'", [$pattern]));
            })->orderBy('property_name')->orderBy('id')->paginate(20)->withQueryString();
        return view('property.water-billing.index', compact('properties','search','month','clientId'));
    }

    public function show(Request $request, int $id) {
        $property = $this->property($request, $id);
        $month = $request->validate(['month'=>'nullable|date_format:Y-m'])['month'] ?? now()->format('Y-m');
        $policy = WaterBillingService::policy($id, $month.'-01');
        $hasPolicies = DB::table('property_water_billing_policies')->where('property_id',$id)->exists();
        $nextPolicy = DB::table('property_water_billing_policies')->where('property_id',$id)
            ->where('effective_month','>',$month.'-01')->orderBy('effective_month')->orderByDesc('id')->first();
        $period = $policy ? WaterBillingService::billPeriod($policy->mode, $month.'-01') : null;
        $units = Unit::where('property_id', $id)->orderBy('unit_number')->get();
        $leases = $policy && $policy->mode !== 'disabled' ? $this->water->leases($id, $period, $policy->mode === 'fixed')->load(['unit','tenant']) : collect();
        $rates = json_decode($policy->unit_amounts ?? '{}', true);
        $invoices = DebtorInvoice::where('property_id', $id)->where(function($q) {
            $q->whereNotNull('water_policy_id')->orWhereRaw("UPPER(TRIM(COALESCE(return_type_id, ''))) IN ('WATER BILL','WABILL')")
                ->orWhereRaw("UPPER(COALESCE(narration, '')) LIKE 'WATER BILL FOR %'")
                ->orWhereIn('item_type_id', DB::table('sys_set_invoiceable_items')->where('billing_code', WaterBillingService::CODE)->select('id'));
        })
            ->whereDate('returns_period', $month.'-01')->with(['tenant','unit'])->orderBy('id')->get();
        $invoiceModes = DB::table('property_water_billing_policies')->whereIn('id', $invoices->pluck('water_policy_id')->filter()->unique())->pluck('mode', 'id');
        foreach ($invoices as $invoice) {
            $invoice->effective_water_payment_rule = WaterBillingService::invoicePaymentRule($invoice->water_payment_rule, $invoiceModes[$invoice->water_policy_id] ?? null);
        }
        $existing = DebtorInvoice::where('property_id', $id)->whereDate('water_bill_period', $period ?? '1900-01-01')->pluck('lease_id')->flip();
        return view('property.water-billing.show', compact('property','month','policy','period','units','leases','rates','invoices','existing','hasPolicies','nextPolicy'));
    }

    public function settings(Request $request, int $id) {
        $property = $this->property($request, $id, 'update_properties');
        $this->decodeRows($request,'rates');
        $data = $request->validate([
            'effective_month'=>'required|date_format:Y-m',
            'mode'=>'required|in:previous,current,fixed,disabled',
            'payment_rule'=>'nullable|in:collected,fully_collected,advance',
            'rates'=>'nullable|array|max:5000', 'rates.*'=>'nullable|numeric|min:0|max:9999999999.99',
        ]);
        $rates = [];
        if ($data['mode'] === 'fixed') {
            $units = Unit::where('property_id', $id)->pluck('id')->map(fn($v)=>(int)$v)->all();
            foreach ($data['rates'] ?? [] as $unit=>$value) {
                if (!ctype_digit((string)$unit) || !in_array((int)$unit, $units, true)) return back()->withErrors(['rates'=>'A unit does not belong to this property.']);
                if ($value !== null && $value !== '') $rates[$unit] = round((float)$value, 2);
            }
        }
        DB::transaction(function () use ($data, $id, $rates, $request) {
            Property::whereKey($id)->lockForUpdate()->firstOrFail();
            $effective=$data['effective_month'].'-01';
            $rule=WaterBillingService::paymentRule($data['mode'],$data['payment_rule'] ?? 'advance');
            $hasPolicies=DB::table('property_water_billing_policies')->where('property_id',$id)->exists();
            if ($hasPolicies && $data['effective_month'] < now()->format('Y-m')) {
                throw \Illuminate\Validation\ValidationException::withMessages(['effective_month'=>'Existing water billing policies cannot be changed for a past month.']);
            }
            $current=WaterBillingService::policy($id,$effective);
            if ($current && ($current->mode!==$data['mode'] || $current->payment_rule!==$rule)
                && DebtorInvoice::where('property_id',$id)->whereNotNull('water_policy_id')->whereDate('returns_period','>=',$effective)->exists()) {
                throw \Illuminate\Validation\ValidationException::withMessages(['effective_month'=>'Water invoices already exist from this month under the original policy. Set a later effective month or reconcile them before changing the billing arrangement.']);
            }
            // A blank rate leaves a saved unit rate unchanged. Enter zero to stop charging a unit.
            // Merge under the property lock so a one-time upload can cover only selected units.
            if ($data['mode'] === 'fixed' && $current?->mode === 'fixed') {
                $rates = array_replace(json_decode($current->unit_amounts ?? '{}', true), $rates);
            }
            DB::table('property_water_billing_policies')->insert([
                'property_id'=>$id, 'effective_month'=>$data['effective_month'].'-01', 'mode'=>$data['mode'],
                'payment_rule'=>$rule,
                'unit_amounts'=>json_encode($rates), 'created_by'=>$request->user()->id,
                'created_at'=>now(), 'updated_at'=>now(),
            ]);
        });
        return redirect()->route('water-billing.show', ['id'=>$id,'month'=>$data['effective_month']])->with('success','Water billing settings saved. Existing invoice amounts and water periods are unchanged.');
    }

    public function template(Request $request, int $id) {
        if ($request->query('kind') === 'fixed') return $this->fixedTemplate($request, $id);
        $property = $this->property($request, $id, 'create_invoices');
        $month = $request->validate(['month'=>'required|date_format:Y-m'])['month'];
        $policy = WaterBillingService::policy($id, $month.'-01');
        abort_unless($policy && in_array($policy->mode, ['previous','current']), 422, 'Select actual-amount water billing first.');
        $period = WaterBillingService::billPeriod($policy->mode,$month.'-01');
        $leases = $this->water->leases($id,$period)->load(['unit','tenant.tenantRecord']);
        if ($leases->isEmpty()) {
            return redirect()->route('water-billing.show',['id'=>$id,'month'=>$month])->withErrors(['file'=>'No eligible tenancies were found for '.date('F Y',strtotime($period)).'. Check the water period and lease records before downloading a template.']);
        }
        $book = new Spreadsheet();
        $sheet = $book->getActiveSheet();
        $sheet->setTitle('Water bills');
        $sheet->fromArray(['Property ID', $id, 'Invoice month', $month, 'Policy ID', $policy->id, 'Water period', $period,'water-bill-v2'], null, 'A1');
        $sheet->getRowDimension(1)->setVisible(false);
        $sheet->mergeCells('A2:C2')->setCellValue('A2','WATER BILL AMOUNTS');
        $sheet->getStyle('A2:C2')->getFont()->setBold(true)->setSize(16)->getColor()->setRGB('FFFFFF');
        $sheet->getStyle('A2:C2')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('173B59');
        $sheet->getRowDimension(2)->setRowHeight(30);
        $client = $property->client;
        foreach ([3=>['Property',trim($property->property_name.' ('.$property->reference_number.')')],4=>['Client / landlord',$client?->names ?? 'Client name not recorded'],5=>['Water bill month',date('F Y',strtotime($period))],6=>['Invoice month',date('F Y',strtotime($month.'-01'))]] as $row=>[$label,$value]) {
            $sheet->setCellValue('A'.$row,$label)->mergeCells('B'.$row.':C'.$row);
            $sheet->setCellValueExplicit('B'.$row,(string)$value,DataType::TYPE_STRING);
            $sheet->getStyle('A'.$row)->getFont()->setBold(true);
            $sheet->getRowDimension($row)->setRowHeight(21);
        }
        $sheet->mergeCells('A7:C7')->setCellValue('A7','Enter only the water amount in the blue column. Leave blank to skip a unit. Do not edit the prefilled details.');
        $sheet->getStyle('A7:C7')->getAlignment()->setWrapText(true)->setVertical('center');
        $sheet->getRowDimension(7)->setRowHeight(32);
        $sheet->fromArray(['Unit code','Tenant name','Water amount (KES)','Lease ID'], null, 'A8');
        $n=9;
        foreach ($leases as $lease) {
            $sheet->setCellValueExplicit('A'.$n,(string)$lease->unit?->unit_code,DataType::TYPE_STRING);
            $sheet->setCellValueExplicit('B'.$n,(string)$lease->tenant?->names,DataType::TYPE_STRING);
            $sheet->setCellValue('D'.$n,$lease->id);
            $sheet->getRowDimension($n)->setRowHeight(20);
            $n++;
        }
        $last=$n-1;
        foreach (['A'=>22,'B'=>42,'C'=>23] as $col=>$width) $sheet->getColumnDimension($col)->setWidth($width);
        foreach (range('D','I') as $col) $sheet->getColumnDimension($col)->setVisible(false);
        $sheet->getStyle('A8:C8')->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
        $sheet->getStyle('A8:C8')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('173B59');
        $sheet->getRowDimension(8)->setRowHeight(23);
        $sheet->getStyle('C9:C'.$last)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('E5F2FF');
        $sheet->getStyle('A9:C'.$last)->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB('A8BBCB');
        $sheet->getStyle('C9:C'.$last)->getNumberFormat()->setFormatCode('#,##0.00');
        $sheet->getStyle('C9:C'.$last)->getProtection()->setLocked(Protection::PROTECTION_UNPROTECTED);
        $sheet->getProtection()->setSheet(true);
        $validation=$sheet->getCell('C9')->getDataValidation();
        $validation->setType(DataValidation::TYPE_DECIMAL)->setOperator(DataValidation::OPERATOR_BETWEEN)->setFormula1('0.01')->setFormula2('9999999999.99')->setAllowBlank(true)->setShowErrorMessage(true)->setErrorTitle('Invalid amount')->setError('Enter a positive water bill amount or leave blank.')->setSqref('C9:C'.$last);
        $sheet->freezePane('A9');
        $sheet->setShowGridlines(false);
        $sheet->setSelectedCell('C9');
        return response()->streamDownload(fn() => (new Xlsx($book))->save('php://output'), 'water-bills-'.$id.'-'.$month.'.xlsx');
    }

    public function preview(Request $request, int $id) {
        if ($request->input('kind') === 'fixed') return $this->fixedPreview($request, $id);
        $this->property($request, $id, 'create_invoices');
        $data = $request->validate(['month'=>'required|date_format:Y-m','file'=>'required|file|mimes:xlsx|max:4096']);
        $month=$data['month'];
        try {
            $policy=WaterBillingService::policy($id,$month.'-01');
            if (!$policy || !in_array($policy->mode,['previous','current'])) throw new RuntimeException('Select actual-amount water billing first.');
            $period=WaterBillingService::billPeriod($policy->mode,$month.'-01');
            $book=IOFactory::createReader('Xlsx')->load($request->file('file')->getRealPath());
            $sheet=$book->getActiveSheet();
            if ((string)$sheet->getCell('B1')->getValue() !== (string)$id || (string)$sheet->getCell('D1')->getValue() !== $month
                || (string)$sheet->getCell('F1')->getValue() !== (string)$policy->id || (string)$sheet->getCell('H1')->getValue() !== $period) throw new RuntimeException('This template belongs to a different property, billing period or policy. Download a fresh template.');
            $v2=$sheet->getCell('I1')->getValue()==='water-bill-v2';
            $first=$v2?9:4;
            $amountColumn=$v2?'C':'D';
            $leaseColumn=$v2?'D':'A';
            $unitColumn=$v2?'A':'B';
            $tenantColumn=$v2?'B':'C';
            if ($sheet->getHighestDataRow()>$first+4999) throw new RuntimeException('Upload at most 5,000 rows.');
            $leases=$this->water->leases($id,$period)->load(['unit','tenant.tenantRecord'])->keyBy('id');
            $amounts=[];
            for ($i=$first;$i<=$sheet->getHighestDataRow();$i++) {
                $raw=$sheet->getCell($amountColumn.$i)->getValue();
                if ($raw === null || $raw === '') continue;
                $leaseId=$sheet->getCell($leaseColumn.$i)->getValue();
                $lease=$leases->get($leaseId);
                if (!$lease || isset($amounts[$leaseId]) || (string)$lease->unit?->unit_code !== (string)$sheet->getCell($unitColumn.$i)->getValue()
                    || (string)$lease->tenant?->names !== (string)$sheet->getCell($tenantColumn.$i)->getValue()) throw new RuntimeException('Row '.$i.': invalid or duplicate tenancy. Download a fresh template.');
                if ($sheet->getCell($amountColumn.$i)->getDataType() === DataType::TYPE_FORMULA || !is_numeric($raw) || !is_finite((float)$raw) || $raw<=0 || $raw>9999999999.99) throw new RuntimeException('Row '.$i.': enter a positive numeric water amount (not a formula).');
                $amounts[$leaseId]=round((float)$raw,2);
            }
            if (!$amounts) throw new RuntimeException('No water amounts were entered.');
            $book->disconnectWorksheets();
            return redirect()->route('water-billing.show',['id'=>$id,'month'=>$month])->with('preview_amounts',$amounts)->with('success','Upload read successfully. Review the populated amounts and post when ready. No invoices have been created yet.');
        } catch (\Throwable $e) {
            return back()->withErrors(['file'=>$e->getMessage()]);
        }
    }

    /** Unit-based fixed rates are set once, including for currently vacant units. */
    private function fixedTemplate(Request $request, int $id) {
        $property = $this->property($request, $id, 'update_properties');
        $month = $request->validate(['month'=>'required|date_format:Y-m'])['month'];
        $units = Unit::where('property_id', $id)->orderBy('unit_number')->orderBy('id')->get();
        if ($units->isEmpty()) return redirect()->route('water-billing.show', ['id'=>$id,'month'=>$month])->withErrors(['rates'=>'This property has no units. Add its units before setting fixed water amounts.']);
        $book = new Spreadsheet();
        $sheet = $book->getActiveSheet();
        $sheet->setTitle('Fixed water rates');
        $sheet->fromArray(['Property ID', $id, 'Template type', 'fixed-water-v1'], null, 'A1');
        $sheet->getRowDimension(1)->setVisible(false);
        $sheet->mergeCells('A2:C2')->setCellValue('A2', 'FIXED MONTHLY WATER AMOUNTS');
        $sheet->getStyle('A2:C2')->getFont()->setBold(true)->setSize(16)->getColor()->setRGB('FFFFFF');
        $sheet->getStyle('A2:C2')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('173B59');
        $sheet->getRowDimension(2)->setRowHeight(30);
        foreach ([3=>['Property',trim($property->property_name.' ('.$property->reference_number.')')],4=>['Client / landlord',$property->client?->names ?? 'Client name not recorded'],5=>['Frequency','Every month until changed'],6=>['Purpose','One-time rate setup (no invoices created)']] as $row=>[$label,$value]) {
            $sheet->setCellValue('A'.$row,$label)->mergeCells('B'.$row.':C'.$row);
            $sheet->setCellValueExplicit('B'.$row,(string)$value,DataType::TYPE_STRING);
            $sheet->getStyle('A'.$row)->getFont()->setBold(true);
            $sheet->getRowDimension($row)->setRowHeight(21);
        }
        $sheet->mergeCells('A7:C7')->setCellValue('A7','Enter monthly amounts in blue. Blank = keep existing rate or skip; zero = no charge. Do not edit unit details.');
        $sheet->getStyle('A7:C7')->getAlignment()->setWrapText(true)->setVertical('center');
        $sheet->getRowDimension(7)->setRowHeight(34);
        $sheet->fromArray(['Unit code','Unit number','Monthly water (KES)','Unit ID'], null, 'A8');
        $n = 9;
        foreach ($units as $unit) {
            $sheet->setCellValueExplicit('A'.$n,(string)$unit->unit_code,DataType::TYPE_STRING);
            $sheet->setCellValueExplicit('B'.$n,(string)$unit->unit_number,DataType::TYPE_STRING);
            $sheet->setCellValue('D'.$n,$unit->id);
            $sheet->getRowDimension($n)->setRowHeight(20);
            $n++;
        }
        $last = $n-1;
        foreach (['A'=>23,'B'=>28,'C'=>25] as $col=>$width) $sheet->getColumnDimension($col)->setWidth($width);
        $sheet->getColumnDimension('D')->setVisible(false);
        $sheet->getStyle('A8:C8')->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
        $sheet->getStyle('A8:C8')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('173B59');
        $sheet->getStyle('C9:C'.$last)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('E5F2FF');
        $sheet->getStyle('A9:C'.$last)->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB('A8BBCB');
        $sheet->getStyle('C9:C'.$last)->getNumberFormat()->setFormatCode('#,##0.00');
        $sheet->getStyle('C9:C'.$last)->getProtection()->setLocked(Protection::PROTECTION_UNPROTECTED);
        $sheet->getProtection()->setSheet(true);
        $sheet->getCell('C9')->getDataValidation()->setType(DataValidation::TYPE_DECIMAL)->setOperator(DataValidation::OPERATOR_BETWEEN)->setFormula1('0')->setFormula2('9999999999.99')->setAllowBlank(true)->setShowErrorMessage(true)->setErrorTitle('Invalid amount')->setError('Enter zero, a positive amount, or leave blank.')->setSqref('C9:C'.$last);
        $sheet->freezePane('A9');
        $sheet->setShowGridlines(false);
        $sheet->setSelectedCell('C9');
        return response()->streamDownload(fn() => (new Xlsx($book))->save('php://output'), 'fixed-water-rates-'.$id.'.xlsx');
    }

    private function fixedPreview(Request $request, int $id) {
        $this->property($request, $id, 'update_properties');
        $data = $request->validate(['month'=>'required|date_format:Y-m','file'=>'required|file|mimes:xlsx|max:4096']);
        $month = $data['month'];
        try {
            $book=IOFactory::createReader('Xlsx')->load($request->file('file')->getRealPath());
            $sheet=$book->getActiveSheet();
            if ((string)$sheet->getCell('B1')->getValue() !== (string)$id || $sheet->getCell('D1')->getValue() !== 'fixed-water-v1') throw new RuntimeException('Download the fixed-rate template for this property.');
            if ($sheet->getHighestDataRow()>5008) throw new RuntimeException('Upload at most 5,000 rows.');
            $units = Unit::where('property_id',$id)->get()->keyBy('id');
            $rates=[];
            for ($i=9;$i<=$sheet->getHighestDataRow();$i++) {
                $cell=$sheet->getCell('C'.$i);
                $raw=$cell->getValue();
                if ($raw === null || $raw === '') continue;
                $unitId=$sheet->getCell('D'.$i)->getValue();
                $unit=$units->get($unitId);
                if (!$unit || array_key_exists($unitId,$rates) || (string)$unit->unit_code !== (string)$sheet->getCell('A'.$i)->getValue()
                    || (string)$unit->unit_number !== (string)$sheet->getCell('B'.$i)->getValue()) throw new RuntimeException('Row '.$i.': invalid or duplicate unit. Download a fresh template.');
                if ($cell->getDataType() === DataType::TYPE_FORMULA || !is_numeric($raw) || !is_finite((float)$raw) || $raw<0 || $raw>9999999999.99) throw new RuntimeException('Row '.$i.': enter zero or a positive numeric monthly amount (not a formula).');
                $rates[$unitId]=round((float)$raw,2);
            }
            $book->disconnectWorksheets();
            if (!$rates) throw new RuntimeException('No fixed water amounts were entered.');
            return redirect()->route('water-billing.show',['id'=>$id,'month'=>$month])->with('preview_rates',$rates)->with('success','Fixed water amounts loaded. Review and save the billing method to apply these rates. No invoices have been created.');
        } catch (\Throwable $e) {
            return redirect()->route('water-billing.show',['id'=>$id,'month'=>$month])->withErrors(['rates'=>$e->getMessage()])->withInput(['mode'=>'fixed']);
        }
    }

    private function decodeRows(Request $request, string $key): void {
        if (!$request->has($key.'_json')) return;
        $rows=json_decode((string)$request->input($key.'_json'),true);
        if (!is_array($rows) || count($rows)>5000) throw \Illuminate\Validation\ValidationException::withMessages([$key=>'Invalid or oversized water billing rows.']);
        foreach (array_keys($rows) as $id) {
            if (!ctype_digit((string)$id) || (int)$id<=0) throw \Illuminate\Validation\ValidationException::withMessages([$key=>'Invalid unit or lease reference.']);
        }
        $request->merge([$key=>$rows]);
    }

    public function post(Request $request, int $id) {
        $property=$this->property($request,$id,'create_invoices');
        $this->decodeRows($request,'amounts');
        $data=$request->validate(['month'=>'required|date_format:Y-m','due'=>'required|date','policy_id'=>'required|integer',
            'amounts'=>'nullable|array|max:5000','amounts.*'=>'nullable|numeric|gt:0|max:9999999999.99']);
        try {
            $count=DB::transaction(function() use ($property,$data) {
                $month=$data['month'].'-01';
                Property::whereKey($property->id)->lockForUpdate()->firstOrFail();
                $policy=WaterBillingService::policy($property->id,$month);
                if (!$policy || (int)$policy->id !== (int)$data['policy_id'] || $policy->mode==='disabled') throw new RuntimeException('Water policy changed. Reload this page.');
                if ($policy->mode==='fixed') return $this->water->generateFixed($month,$data['due'],$property->id);
                $count=0;
                foreach ($data['amounts'] ?? [] as $lease=>$amount) {
                    if ($amount===null || $amount==='') continue;
                    if ($this->water->post($property,(int)$lease,$month,$data['due'],(float)$amount,(int)$policy->id)) $count++;
                }
                if (!$count) throw new RuntimeException('Enter at least one water bill amount.');
                return $count;
            });
            return redirect()->route('water-billing.show',['id'=>$id,'month'=>$data['month']])->with('success',"$count water invoice(s) posted successfully.");
        } catch (\Throwable $e) {
            return back()->withInput()->withErrors(['amounts'=>$e->getMessage()]);
        }
    }
}
