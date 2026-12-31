<?php

namespace App\Services\Supply;

use App\Models\Equipment\Place;
use App\Models\Supply\Stock;
use App\Models\Supply\Supply;
use App\Services\Equipment\DeskRefusal;
use App\Services\Equipment\ReadsSheets;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;

/**
 * The first list of supplies, with what is on the shelves today, from a spreadsheet.
 * read() only looks; save() adds everything or nothing.
 */
class SupplyImport
{
    use ReadsSheets;

    public const MOST_ROWS = 2000;

    /** key => [heading, example, what it is for] */
    public static function columns(): array
    {
        return [
            'name' => [__('Supply'), 'A4 paper', __('What it is. The only column you must fill.')],
            'kind' => [__('Kind'), 'Stationery', __('Stationery, Cleaning, Nursing lab... The same word for the same kind.')],
            'unit' => [__('Counted in'), 'ream', __('Ream, box, litre, piece... Empty means piece.')],
            'quantity' => [__('Quantity now'), '40', __('How many are on the shelf today. Leave it empty if there is none.')],
            'place' => [__('Store or room'), 'Main store', __('Where they are. A room not yet in the system is added.')],
            'expiry' => [__('Expiry date'), '', __('Day/month/year. Only for things that expire.')],
            'least' => [__('Warn me at'), '10', __('The system warns you when this many or fewer are left.')],
            'cost' => [__('Price of one'), '3500', __('What one costs, in FCFA.')],
            'notes' => [__('Notes'), '', ''],
        ];
    }

    public function template(): Spreadsheet
    {
        $book = new Spreadsheet();
        $sheet = $book->getActiveSheet()->setTitle(__('Supplies'));
        $help = $book->createSheet()->setTitle(__('How to fill it'));
        $help->fromArray([__('Column'), __('How to fill it')], null, 'A1');
        $col = 1;
        foreach (self::columns() as [$heading, $example, $about]) {
            $sheet->setCellValueExplicitByColumnAndRow($col, 1, $heading, DataType::TYPE_STRING);
            $sheet->setCellValueExplicitByColumnAndRow($col, 2, $col === 1 ? __('Example: :item', ['item' => $example]) : $example, DataType::TYPE_STRING);
            $sheet->getColumnDimensionByColumn($col)->setWidth(max(14, mb_strlen($heading) + 5));
            $help->setCellValueExplicitByColumnAndRow(1, $col + 1, $heading, DataType::TYPE_STRING);
            $help->setCellValueExplicitByColumnAndRow(2, $col + 1, $about, DataType::TYPE_STRING);
            $col++;
        }
        $help->setCellValueExplicitByColumnAndRow(2, $col + 2, __('The same supply in two rooms, or with two expiry dates: write it on two rows, with exactly the same name.'), DataType::TYPE_STRING);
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

    /** @return array{lines: array, problems: array, newPlaces: string[], supplies: int, value: float} */
    public function read(string $path): array
    {
        $out = ['lines' => [], 'problems' => [], 'newPlaces' => [], 'supplies' => 0, 'value' => 0.0];
        try {
            $sheet = IOFactory::createReaderForFile($path)->load($path)->getSheet(0);
        } catch (\Throwable $e) {
            $out['problems'][] = ['row' => null, 'text' => __('The file could not be opened. Save it as an Excel file (.xlsx) and try again.')];

            return $out;
        }
        $headings = [];
        foreach (self::columns() as $key => [$heading]) {
            $headings[$this->plain($heading)] = $key;
        }
        $map = [];
        for ($c = 1; $c <= min(60, Coordinate::columnIndexFromString($sheet->getHighestDataColumn())); $c++) {
            $key = $headings[$this->plain((string) $this->value($sheet, $c, 1))] ?? null;
            if ($key && !in_array($key, $map, true)) {
                $map[$c] = $key;
            }
        }
        if (!in_array('name', $map, true)) {
            $out['problems'][] = ['row' => 1, 'text' => __('There is no column called ":name" in the first row. Use the file from "Download the empty file".', ['name' => __('Supply')])];

            return $out;
        }

        $places = Place::all()->keyBy(fn ($p) => $this->plain($p->name));
        $have = Supply::with('stocks')->get()->keyBy(fn ($s) => mb_strtolower($s->name));
        $first = [];
        $seen = [];
        $lastRow = $sheet->getHighestDataRow();
        for ($r = 2; $r <= min($lastRow, self::MOST_ROWS + 2); $r++) {
            $row = array_fill_keys(array_keys(self::columns()), '');
            foreach ($map as $c => $key) {
                $row[$key] = $this->value($sheet, $c, $r);
            }
            if (!array_filter($row, fn ($v) => trim((string) $v) !== '')
                || str_starts_with(trim((string) $row['name']), trim(__('Example: :item', ['item' => ''])))) {
                continue;
            }
            $say = function (string $text) use (&$out, $r) { $out['problems'][] = ['row' => $r, 'text' => $text]; };
            $text = function (string $key, int $most) use ($row, $say) {
                $v = trim(preg_replace('/\s+/u', ' ', (string) $row[$key]));
                if (mb_strlen($v) > $most) {
                    $say(__(':column is too long (:most letters at most).', ['column' => self::columns()[$key][0], 'most' => $most]));
                }

                return $v === '' ? null : mb_substr($v, 0, $most);
            };

            $name = $text('name', 150);
            if (!$name) {
                $say(__('The supply has no name.'));
                continue;
            }
            $key = mb_strtolower($name);
            $known = $have[$key] ?? null;
            $unit = $text('unit', 40);
            if (isset($first[$key]['unit']) && $unit && mb_strtolower($unit) !== mb_strtolower($first[$key]['unit'])) {
                $say(__(':name is counted in ":a" in row :row and in ":b" here. Use one of them.', ['name' => $name, 'a' => $first[$key]['unit'], 'b' => $unit, 'row' => $first[$key]['row']]));
            } elseif ($known && $unit && mb_strtolower($unit) !== mb_strtolower($known->unit)) {
                $say(__(':name is already in the system, counted in ":unit".', ['name' => $name, 'unit' => $known->unit]));
            }

            $q = trim((string) $row['quantity']);
            $quantity = $q === '' || (is_numeric($q) && (float) $q == 0.0) ? 0.0 : SupplyStore::quantity($q);
            if ($quantity === null) {
                $say(__('The quantity ":q" is not a number above zero.', ['q' => $q]));
                $quantity = 0.0;
            }
            $placeName = $text('place', 120);
            $place = $placeName ? ($places[$this->plain($placeName)] ?? null) : null;
            if ($quantity > 0 && !$placeName) {
                $say(__('Say in which store or room the :name is.', ['name' => $name]));
            }
            if ($place && !$place->status) {
                $say(__(':room is marked as not in use.', ['room' => $place->name]));
            }
            if ($placeName && !$place) {
                $out['newPlaces'][$this->plain($placeName)] ??= $placeName;
            }
            $expiry = $this->date($row['expiry']);
            if ($expiry === false) {
                $say(__('"Expiry date" is not a date written day/month/year.'));
                $expiry = null;
            }
            $lot = $expiry ? $expiry->toDateString() : Stock::NONE;
            if ($quantity > 0 && $placeName) {
                $spot = $key . '|' . $this->plain($placeName) . '|' . $lot;
                if (isset($seen[$spot])) {
                    $say(__('The same supply, room and expiry date are already in row :row. Put the quantities together.', ['row' => $seen[$spot]]));
                }
                $seen[$spot] ??= $r;
                if ($known && $place && ($known->stocks->where('place_id', $place->id)->isNotEmpty())) {
                    $say(__(':name already has a stock in :room. Use "Receive a delivery" for new ones, or a count to correct it.', ['name' => $name, 'room' => $place->name]));
                }
            }
            $least = trim((string) $row['least']) === '' ? null : SupplyStore::quantity($row['least']);
            if ($least === null && trim((string) $row['least']) !== '' && trim((string) $row['least']) !== '0') {
                $say(__('":column" has to be a number.', ['column' => self::columns()['least'][0]]));
            }
            $cost = $this->money($row['cost']);
            if ($cost === false) {
                $say(__('The price ":cost" is not an amount.', ['cost' => trim((string) $row['cost'])]));
                $cost = null;
            }

            $out['supplies'] += !$known && !isset($first[$key]) ? 1 : 0;
            $first[$key] ??= ['row' => $r, 'unit' => $unit];
            $out['value'] += $quantity * (float) $cost;
            $out['lines'][] = [
                'row' => $r, 'name' => $known->name ?? $name, 'known' => (bool) $known, 'quantity' => $quantity, 'lot' => $lot,
                'place' => $placeName, 'place_new' => $placeName && !$place, 'place_id' => $place->id ?? null,
                'data' => ['kind' => $text('kind', 80), 'unit' => $unit ?: ($known->unit ?? __('piece')), 'least' => $least, 'last_cost' => $cost, 'notes' => $text('notes', 500)],
            ];
        }
        if (!$out['lines'] && !$out['problems']) {
            $out['problems'][] = ['row' => null, 'text' => __('The file has no supplies in it. Fill it from row 3, one supply on each row.')];
        }
        if ($lastRow > self::MOST_ROWS + 2) {
            $out['problems'][] = ['row' => null, 'text' => __('One file can hold :most rows at most. Split it in two.', ['most' => number_format(self::MOST_ROWS)])];
        }

        return $out;
    }

    /** Add everything the file holds. Returns how many supplies are new. */
    public function save(array $read, int $by): int
    {
        if ($read['problems']) {
            throw new DeskRefusal(__('The file still has something to correct. Nothing was added.'));
        }

        return DB::transaction(function () use ($read, $by) {
            $store = app(SupplyStore::class);
            $slip = SupplyStore::slip();
            $rooms = [];
            foreach ($read['newPlaces'] as $key => $name) {
                $rooms[$key] = Place::firstOrCreate(['name' => $name], ['kind' => preg_match('/\blab/i', $name) ? 'lab' : (preg_match('/office/i', $name) ? 'office' : 'store'), 'status' => true])->id;
            }
            $new = 0;
            foreach ($read['lines'] as $l) {
                $supply = Supply::firstOrCreate(['name' => $l['name']], $l['data'] + ['expires' => $l['lot'] !== Stock::NONE, 'status' => true, 'created_by' => $by]);
                $new += $supply->wasRecentlyCreated ? 1 : 0;
                // What a later row adds that the first left empty.
                $supply->fill(array_filter($l['data'], fn ($v, $k) => $v !== null && $supply->{$k} === null, ARRAY_FILTER_USE_BOTH));
                $supply->expires = $supply->expires || $l['lot'] !== Stock::NONE;
                $supply->save();
                if ($l['quantity'] > 0) {
                    $store->opening($supply, Place::findOrFail($l['place_id'] ?? $rooms[$this->plain($l['place'])]), $l['quantity'], $l['lot'], $slip);
                }
            }

            return $new;
        });
    }
}
