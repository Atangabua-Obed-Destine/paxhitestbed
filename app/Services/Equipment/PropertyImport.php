<?php

namespace App\Services\Equipment;

use App\Models\Equipment\Desk;
use App\Models\Equipment\Item;
use App\Models\Equipment\Place;
use App\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as SheetDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;

/**
 * The school's own list of property, from a spreadsheet.
 *
 * read() works out what the file would add and says what is wrong with it,
 * without saving. save() adds everything or nothing.
 */
class PropertyImport
{
    /** The most items one file may add. */
    public const MOST = 2000;

    /** key => [heading, example, what it is for] */
    public static function columns(): array
    {
        return [
            'name' => [__('Item'), 'HP ProBook laptop', __('What it is. The only column you must fill.')],
            'category' => [__('Kind'), 'Laptop', __('Laptop, projector, microscope, chair... The same word for the same kind.')],
            'quantity' => [__('Quantity'), '30', __('How many alike. Each one gets its own code. Empty means 1.')],
            'code' => [__('First code'), 'LAP-001', __('Leave it empty and the system numbers them for you.')],
            'place' => [__('Room or lab'), 'Computer lab', __('Where it is kept. A room not yet in the system is added.')],
            'keeper' => [__('Person responsible'), '', __('Their staff ID or email address.')],
            'brand' => [__('Brand and model'), 'HP ProBook 450 G8', ''],
            'serial_number' => [__('Serial number'), '', __('Only when the quantity is 1.')],
            'condition' => [__('Condition'), 'Good', __('Good, Worn or Poor.')],
            'bought_on' => [__('Date bought'), '15/09/2026', __('Day/month/year.')],
            'cost' => [__('Cost of each'), '350000', __('For one item, not for all of them.')],
            'supplier' => [__('Bought from'), '', ''],
            'warranty_until' => [__('Warranty until'), '15/09/2027', __('Day/month/year.')],
            'lendable' => [__('Can be lent'), 'Yes', __('Yes for laptops and projectors, No for tables and chairs. Empty means No.')],
            'students_may_borrow' => [__('Students may borrow'), 'No', __('Yes or No. Empty means No.')],
            'desk' => [__('Lent from'), '', __('The lending desk, as named in Settings.')],
            'accessories' => [__('Goes with it'), 'Charger, Bag', __('Separate them with commas.')],
            'notes' => [__('Notes'), '', ''],
        ];
    }

    public function __construct(protected PropertyRegister $register)
    {
    }

    /** The empty file to fill, with one example line and a page explaining each column. */
    public function template(): Spreadsheet
    {
        $book = new Spreadsheet();
        $sheet = $book->getActiveSheet()->setTitle(__('Property'));
        $help = $book->createSheet()->setTitle(__('How to fill it'));
        $help->fromArray([__('Column'), __('How to fill it')], null, 'A1');
        $col = 1;
        foreach (self::columns() as [$heading, $example, $about]) {
            $sheet->setCellValueExplicitByColumnAndRow($col, 1, $heading, DataType::TYPE_STRING);
            $sheet->setCellValueExplicitByColumnAndRow($col, 2, $example === '' ? '' : ($col === 1 ? __('Example: :item', ['item' => $example]) : $example), DataType::TYPE_STRING);
            $sheet->getColumnDimensionByColumn($col)->setWidth(max(14, mb_strlen($heading) + 5));
            $help->setCellValueExplicitByColumnAndRow(1, $col + 1, $heading, DataType::TYPE_STRING);
            $help->setCellValueExplicitByColumnAndRow(2, $col + 1, $about, DataType::TYPE_STRING);
            $col++;
        }
        $last = $sheet->getHighestColumn();
        $sheet->getStyle('A1:' . $last . '1')->getFont()->setBold(true);
        $sheet->getStyle('A2:' . $last . '2')->getFont()->setItalic(true)->getColor()->setRGB('7A8699');
        $sheet->getColumnDimension('A')->setWidth(34);
        $sheet->freezePane('B2');
        $help->getStyle('A1:B1')->getFont()->setBold(true);
        $help->getColumnDimension('A')->setWidth(24);
        $help->getColumnDimension('B')->setWidth(80);

        return $book;
    }

    /**
     * @return array{lines: array, problems: array, newPlaces: string[], items: int, value: float}
     */
    public function read(string $path): array
    {
        $out = ['lines' => [], 'problems' => [], 'newPlaces' => [], 'items' => 0, 'value' => 0.0];
        try {
            $reader = IOFactory::createReaderForFile($path);
            $reader->setReadDataOnly(false);
            $sheet = $reader->load($path)->getSheet(0);
        } catch (\Throwable $e) {
            $out['problems'][] = ['row' => null, 'text' => __('The file could not be opened. Save it as an Excel file (.xlsx) and try again.')];

            return $out;
        }

        $headings = [];
        foreach (self::columns() as $key => [$heading]) {
            $headings[$this->plain($heading)] = $key;
        }
        $map = [];
        $lastCol = min(60, \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($sheet->getHighestDataColumn()));
        for ($c = 1; $c <= $lastCol; $c++) {
            $key = $headings[$this->plain((string) $this->value($sheet, $c, 1))] ?? null;
            if ($key && !in_array($key, $map, true)) {
                $map[$c] = $key;
            }
        }
        if (!in_array('name', $map, true)) {
            $out['problems'][] = ['row' => 1, 'text' => __('There is no column called ":name" in the first row. Use the file from "Download the empty file".', ['name' => __('Item')])];

            return $out;
        }

        $places = Place::all()->keyBy(fn ($p) => $this->plain($p->name));
        $desks = Desk::all()->keyBy(fn ($d) => $this->plain($d->name));
        $promised = [];
        $serials = [];
        $lastRow = min(5001, $sheet->getHighestDataRow());

        for ($r = 2; $r <= $lastRow; $r++) {
            $row = array_fill_keys(array_keys(self::columns()), '');
            foreach ($map as $c => $key) {
                $row[$key] = $this->value($sheet, $c, $r);
            }
            if (!array_filter($row, fn ($v) => trim((string) $v) !== '')) {
                continue;
            }
            $example = __('Example: :item', ['item' => '']);
            if (str_starts_with(trim((string) $row['name']), trim($example))) {
                continue;
            }

            $wrong = [];
            $say = function (string $text) use (&$wrong) { $wrong[] = $text; };
            $text = function (string $key, int $most) use ($row, $say) {
                $v = trim((string) $row[$key]);
                if (mb_strlen($v) > $most) {
                    $say(__(':column is too long (:most letters at most).', ['column' => self::columns()[$key][0], 'most' => $most]));
                }

                return $v === '' ? null : mb_substr($v, 0, $most);
            };

            $name = $text('name', 150);
            if (!$name) {
                $say(__('The item has no name.'));
            }
            $kind = $text('category', 80);

            $q = trim((string) $row['quantity']);
            $many = $q === '' ? 1 : (is_numeric($q) && (float) $q == (int) $q ? (int) $q : 0);
            if ($many < 1 || $many > PropertyRegister::MOST_AT_ONCE) {
                $say(__('The quantity has to be a whole number from 1 to :most.', ['most' => PropertyRegister::MOST_AT_ONCE]));
                $many = 1;
            }

            $codes = [];
            if ($name) {
                try {
                    $codes = $this->register->codes($many, (string) $row['code'], $kind, $name, array_keys($promised));
                    if ($problem = $this->register->codeProblem($codes)) {
                        $say($problem);
                    }
                    $twice = array_values(array_filter($codes, fn ($c) => isset($promised[$c])));
                    if ($twice) {
                        $say(__('Code :code is already used in row :row.', ['code' => $twice[0], 'row' => $promised[$twice[0]]]));
                    }
                    foreach ($codes as $c) {
                        $promised[$c] = $promised[$c] ?? $r;
                    }
                } catch (DeskRefusal $e) {
                    $say($e->getMessage());
                }
            }

            $placeName = $text('place', 120);
            $place = $placeName ? ($places[$this->plain($placeName)] ?? null) : null;
            if ($placeName && !$place) {
                $out['newPlaces'][$this->plain($placeName)] = $out['newPlaces'][$this->plain($placeName)] ?? $placeName;
            } elseif ($place && !$place->status) {
                $say(__(':room is marked as not in use.', ['room' => $place->name]));
            }

            $keeper = null;
            if ($who = trim((string) $row['keeper'])) {
                $found = User::where('status', '1')->where(fn ($w) => $w->where('staff_id', $who)->orWhere('email', $who))->get(['id', 'first_name', 'last_name']);
                $found->count() === 1 ? $keeper = $found->first() : $say(__('No active member of staff has the ID or email ":who".', ['who' => $who]));
            }

            $serial = $text('serial_number', 120);
            if ($serial) {
                $s = mb_strtolower($serial);
                if ($many > 1) {
                    $say(__('A serial number belongs to one item: give each one its own row, or leave the serial number empty.'));
                } elseif (isset($serials[$s])) {
                    $say(__('Serial number :serial is also in row :row.', ['serial' => $serial, 'row' => $serials[$s]]));
                } elseif ($holder = $this->register->serialHolder($serial)) {
                    $say(__('Serial number :serial is already listed as :code (:name).', ['serial' => $serial, 'code' => $holder->code, 'name' => $holder->name]));
                }
                $serials[$s] = $serials[$s] ?? $r;
            }

            $condition = null;
            if ($c = $this->plain((string) $row['condition'])) {
                $condition = ['good' => 'good', 'new' => 'good', 'worn' => 'worn', 'wornbutworks' => 'worn', 'fair' => 'worn', 'poor' => 'poor', 'bad' => 'poor'][$c] ?? null;
                if (!$condition) {
                    $say(__('The condition has to be Good, Worn or Poor.'));
                }
            }

            $bought = $this->date($row['bought_on']);
            if ($bought === false || ($bought && $bought->isFuture())) {
                $say(__('"Date bought" is not a past date written day/month/year.'));
                $bought = null;
            }
            $warranty = $this->date($row['warranty_until']);
            if ($warranty === false) {
                $say(__('"Warranty until" is not a date written day/month/year.'));
                $warranty = null;
            }
            $cost = $this->money($row['cost']);
            if ($cost === false) {
                $say(__('The cost ":cost" is not an amount.', ['cost' => trim((string) $row['cost'])]));
                $cost = null;
            }

            $yes = function (string $key) use ($row, $say) {
                $v = $this->plain((string) $row[$key]);
                if (in_array($v, ['yes', 'y', 'oui', '1', 'true'], true)) {
                    return true;
                }
                if (!in_array($v, ['', 'no', 'n', 'non', '0', 'false'], true)) {
                    $say(__(':column has to be Yes or No.', ['column' => self::columns()[$key][0]]));
                }

                return false;
            };
            $lendable = $yes('lendable');
            $students = $yes('students_may_borrow');
            if ($students && !$lendable) {
                $say(__('Students may borrow it, but "Can be lent" is not Yes.'));
            }
            $desk = null;
            if ($d = trim((string) $row['desk'])) {
                $desk = $desks[$this->plain($d)] ?? null;
                if (!$desk) {
                    $say(__('There is no lending desk called ":desk".', ['desk' => $d]));
                }
            }

            $out['lines'][] = [
                'row' => $r,
                'many' => $many,
                'codes' => $codes,
                'place' => $placeName,
                'place_new' => $placeName && !$place,
                'keeper' => $keeper ? $keeper->name : null,
                'data' => [
                    'name' => $name, 'category' => $kind, 'place_id' => $place->id ?? null, 'keeper_id' => $keeper->id ?? null,
                    'brand' => $text('brand', 120), 'serial_number' => $serial, 'condition' => $condition,
                    'bought_on' => $bought ? $bought->toDateString() : null, 'cost' => $cost, 'supplier' => $text('supplier', 150),
                    'warranty_until' => $warranty ? $warranty->toDateString() : null,
                    'lendable' => $lendable, 'students_may_borrow' => $lendable && $students, 'desk_id' => $desk->id ?? null,
                    'accessories' => collect(preg_split('/[\r\n,;]+/', (string) $row['accessories']))->map(fn ($a) => trim($a))->filter()->unique()->take(20)->values()->all(),
                    'notes' => $text('notes', 2000), 'state' => Item::ACTIVE,
                ],
            ];
            foreach ($wrong as $w) {
                $out['problems'][] = ['row' => $r, 'text' => $w];
            }
            $out['items'] += $many;
            $out['value'] += $many * (float) $cost;
        }

        if (!$out['lines'] && !$out['problems']) {
            $out['problems'][] = ['row' => null, 'text' => __('The file has no items in it. Fill it from row 3, one kind of item on each row.')];
        }
        if ($sheet->getHighestDataRow() > 5001 || $out['items'] > self::MOST) {
            $out['problems'][] = ['row' => null, 'text' => __('One file can add :most items at most. Split it in two.', ['most' => number_format(self::MOST)])];
        }

        return $out;
    }

    /** Add everything the file holds. Returns the new items' ids. */
    public function save(array $read, int $by): array
    {
        if ($read['problems']) {
            throw new DeskRefusal(__('The file still has something to correct. Nothing was added.'));
        }

        return DB::transaction(function () use ($read, $by) {
            $rooms = [];
            foreach ($read['newPlaces'] as $key => $name) {
                $kind = preg_match('/\blab/i', $name) ? 'lab' : (preg_match('/office/i', $name) ? 'office' : (preg_match('/store/i', $name) ? 'store' : (preg_match('/library/i', $name) ? 'library' : (preg_match('/class|hall|amphi/i', $name) ? 'classroom' : 'other'))));
                $rooms[$key] = Place::firstOrCreate(['name' => $name], ['kind' => $kind, 'status' => true])->id;
            }
            $ids = [];
            foreach ($read['lines'] as $line) {
                if ($problem = $this->register->codeProblem($line['codes'])) {
                    throw new DeskRefusal($problem);
                }
                $data = $line['data'];
                if ($line['place_new']) {
                    $data['place_id'] = $rooms[$this->plain($line['place'])];
                }
                foreach ($line['codes'] as $code) {
                    $ids[] = Item::create(['code' => $code, 'created_by' => $by] + $data)->id;
                }
            }

            return $ids;
        });
    }

    // ── Cells ─────────────────────────────────────────────────────────────

    protected function value($sheet, int $col, int $row)
    {
        $cell = $sheet->getCellByColumnAndRow($col, $row);
        try {
            $v = $cell->isFormula() ? $cell->getCalculatedValue() : $cell->getValue();
        } catch (\Throwable $e) {
            $v = '';
        }
        if ($v instanceof \PhpOffice\PhpSpreadsheet\RichText\RichText) {
            $v = $v->getPlainText();
        }
        if (is_numeric($v) && !is_string($v) && SheetDate::isDateTime($cell)) {
            return SheetDate::excelToDateTimeObject($v)->format('d/m/Y');
        }

        return is_bool($v) ? ($v ? 'yes' : 'no') : $v;
    }

    protected function plain(string $s): string
    {
        return preg_replace('/[^a-z0-9]+/', '', Str::lower(Str::ascii($s)));
    }

    /** @return Carbon|null|false null when empty, false when it is not a date */
    protected function date($v)
    {
        $v = trim((string) $v);
        if ($v === '') {
            return null;
        }
        if (preg_match('#^(\d{4})-(\d{1,2})-(\d{1,2})#', $v, $m)) {
            [$y, $mo, $d] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } elseif (preg_match('#^(\d{1,2})[/.\- ](\d{1,2})[/.\- ](\d{4})$#', $v, $m)) {
            [$d, $mo, $y] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } else {
            return false;
        }

        return checkdate($mo, $d, $y) && $y >= 1950 && $y <= 2100 ? Carbon::create($y, $mo, $d) : false;
    }

    /** "350 000", "350,000", "350.000 FCFA" and 350000 are the same amount. */
    protected function money($v)
    {
        if (is_int($v) || is_float($v)) {
            return $v >= 0 && $v < 1e12 ? round((float) $v, 2) : false;
        }
        $v = trim(preg_replace('/f?cfa|xaf|frs?/i', '', str_replace(["\u{00A0}", "\u{202F}"], ' ', (string) $v)));
        if ($v === '') {
            return null;
        }
        if (preg_match('/^\d{1,3}([ .,]\d{3})+$/', $v)) {
            $v = preg_replace('/[ .,]/', '', $v);
        }

        return is_numeric($v) && $v >= 0 && $v < 1e12 ? round((float) $v, 2) : false;
    }
}
