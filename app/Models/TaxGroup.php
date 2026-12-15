<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Carbon\Carbon;

class TaxGroup extends Model
{
    /**
     * The attributes that are mass assignable.
     *
     * @var array
     */
    protected $fillable = [
        'title', 'code', 'description', 'is_progressive', 'status',
        'effective_from', 'effective_to', 'display_order', 'liability_account_id',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array
     */
    protected $casts = [
        'is_progressive' => 'boolean',
        'status' => 'boolean',
        'effective_from' => 'date',
        'effective_to' => 'date',
    ];

    /**
     * Get the tax brackets for this group.
     */
    public function brackets()
    {
        return $this->hasMany(TaxSetting::class, 'tax_group_id')
                    ->orderBy('bracket_order', 'asc')
                    ->orderBy('min_amount', 'asc');
    }

    /**
     * Get active brackets for this group.
     */
    public function activeBrackets()
    {
        return $this->brackets()->where('status', 1);
    }

    /**
     * Scope a query to only include active tax groups.
     */
    public function scopeActive($query)
    {
        return $query->where('status', 1);
    }

    /**
     * Scope a query to only include groups effective on a given date.
     */
    public function scopeEffectiveOn($query, $date = null)
    {
        $date = $date ? Carbon::parse($date) : Carbon::today();
        
        return $query->where(function($q) use ($date) {
            $q->whereNull('effective_from')
              ->orWhere('effective_from', '<=', $date);
        })->where(function($q) use ($date) {
            $q->whereNull('effective_to')
              ->orWhere('effective_to', '>=', $date);
        });
    }

    /**
     * Scope to order by display order.
     */
    public function scopeOrdered($query)
    {
        return $query->orderBy('display_order', 'asc')->orderBy('title', 'asc');
    }

    /**
     * Get active and effective tax groups with their brackets.
     */
    public static function getEffectiveGroups($date = null)
    {
        return static::active()
            ->effectiveOn($date)
            ->ordered()
            ->with(['brackets' => function($query) use ($date) {
                $query->where('status', 1)
                      ->where(function($q) use ($date) {
                          $date = $date ? Carbon::parse($date) : Carbon::today();
                          $q->whereNull('effective_from')
                            ->orWhere('effective_from', '<=', $date);
                      })
                      ->where(function($q) use ($date) {
                          $date = $date ? Carbon::parse($date) : Carbon::today();
                          $q->whereNull('effective_to')
                            ->orWhere('effective_to', '>=', $date);
                      })
                      ->orderBy('bracket_order', 'asc')
                      ->orderBy('min_amount', 'asc');
            }])
            ->get();
    }

    /**
     * Calculate progressive tax for a given salary.
     * 
     * @param float $salary The salary to calculate tax on
     * @param \Illuminate\Support\Collection|null $exemptions Staff exemptions keyed by tax_setting_id
     * @return array ['amount' => float, 'breakdown' => array]
     */
    public function calculateTax($salary, $exemptions = null, $date = null)
    {
        $breakdown = [];

        $brackets = $this->bracketsInForce();

        // Step lookup: a salary is taxed by the SINGLE applicable bracket — the
        // active bracket with the highest min_amount that does not exceed the
        // salary. Tax is applied once (never summed across bands). This matches
        // the institution's tax-table design (each band = the tax for that level).
        $bracket = null;
        foreach ($brackets as $candidate) {
            if ($salary >= $candidate->min_amount) {
                if ($bracket === null || $candidate->min_amount >= $bracket->min_amount) {
                    $bracket = $candidate;
                }
            }
        }

        if ($bracket === null) {
            // Salary is below every band — no tax in this group.
            return [
                'group_id' => $this->id,
                'group_title' => $this->title,
                'is_progressive' => $this->is_progressive,
                'amount' => 0,
                'breakdown' => [],
            ];
        }

        // Check for exemption (expired exemptions do not apply)
        $isExempt = $exemptions && $exemptions->has($bracket->id);
        $exemption = $isExempt ? $exemptions->get($bracket->id) : null;
        if ($exemption && $exemption->isExpired($date)) {
            $isExempt = false;
            $exemption = null;
        }

        // Tax-free allowance applies to percentage taxes
        $taxableAmount = max(0, $salary - $bracket->max_no_taxable_amount);

        $bracketTax = 0;
        $taxInfo = [
            'bracket_id' => $bracket->id,
            'title' => $bracket->title,
            'range' => $bracket->min_amount . ' - ' . $bracket->max_amount,
            'taxable_amount' => $taxableAmount,
            'rate' => null,
            'tax_amount' => 0,
            'is_exempt' => $isExempt,
            'custom_rate' => false,
        ];

        if ($isExempt) {
            // Handle exemption with possible custom rate
            if ($exemption->custom_percentage && $bracket->tax_type == 1) {
                $bracketTax = ($taxableAmount / 100) * $exemption->custom_percentage;
                $taxInfo['rate'] = $exemption->custom_percentage . '% (custom)';
                $taxInfo['custom_rate'] = true;
            } elseif ($exemption->custom_fixed_amount && $bracket->tax_type == 2) {
                $bracketTax = $exemption->custom_fixed_amount;
                $taxInfo['rate'] = $exemption->custom_fixed_amount . ' (custom fixed)';
                $taxInfo['custom_rate'] = true;
            }
            // Else fully exempt, tax remains 0
        } else {
            // Normal tax calculation
            if ($bracket->tax_type == 2) {
                // Fixed amount
                $bracketTax = $bracket->fixed_amount;
                $taxInfo['rate'] = $bracket->fixed_amount . ' (fixed)';
            } else {
                // Percentage
                $bracketTax = ($taxableAmount / 100) * $bracket->percentange;
                $taxInfo['rate'] = $bracket->percentange . '%';
            }
        }

        $taxInfo['tax_amount'] = $bracketTax;
        $breakdown[] = $taxInfo;

        return [
            'group_id' => $this->id,
            'group_title' => $this->title,
            'is_progressive' => $this->is_progressive,
            'amount' => $bracketTax,
            'breakdown' => $breakdown,
        ];
    }

    /**
     * The salary ranges this group's bands do not cover.
     *
     * Selection is a step-lookup: the band with the highest min_amount at or
     * below the salary, with max_amount never consulted. That is deliberate —
     * each band states the tax due at that level — but it means an incomplete
     * table fails silently rather than loudly: a salary that falls in a hole
     * is quietly charged the band below it, and any salary above the last band
     * is charged the last band's figure forever.
     *
     * So the gaps cannot be seen in the numbers; they have to be reported.
     *
     * @return array{gaps: array<int,array{from:float,to:float,charged_as:string}>, open_top: ?array{from:float,band:string}}
     */
    public function coverageGaps(): array
    {
        $bands = $this->bracketsInForce()
            ->sortBy('min_amount')->values();

        if ($bands->isEmpty()) {
            return ['gaps' => [], 'open_top' => null];
        }

        $gaps = [];

        foreach ($bands as $i => $band) {
            $next = $bands->get($i + 1);

            if (!$next) {
                break;
            }

            // A hole between one band's ceiling and the next one's floor.
            // Salaries in it are charged this band's figure, not nothing.
            if ($next->min_amount > $band->max_amount + 1) {
                $gaps[] = [
                    'from' => (float) $band->max_amount + 1,
                    'to' => (float) $next->min_amount - 1,
                    'charged_as' => $band->title,
                ];
            }
        }

        $top = $bands->last();

        // Every band has a ceiling, and step-lookup ignores it, so there is
        // always a range above the last band charged at the last band's rate.
        // Whether that matters depends on what people actually earn, which is
        // the caller's business — a ceiling of 50,000,000 is harmless, one of
        // 180,000 is not. So the ceiling is reported plainly rather than
        // judged against a magic number here.
        $openTop = $top->max_amount > 0
            ? ['from' => (float) $top->max_amount + 1, 'band' => $top->title]
            : null;

        return ['gaps' => $gaps, 'open_top' => $openTop];
    }

    /** Does this salary fall in one of the group's uncovered ranges? */
    public function gapFor($salary): ?array
    {
        $coverage = $this->coverageGaps();

        foreach ($coverage['gaps'] as $gap) {
            if ($salary >= $gap['from'] && $salary <= $gap['to']) {
                return $gap;
            }
        }

        if ($coverage['open_top'] && $salary >= $coverage['open_top']['from']) {
            return [
                'from' => $coverage['open_top']['from'],
                'to' => null,
                'charged_as' => $coverage['open_top']['band'],
            ];
        }

        return null;
    }

    /**
     * Get the single applicable bracket for a salary using step-lookup
     * (highest active min_amount ≤ salary), or null if salary is below all bands.
     * Shared so employer-side calculation selects the same bracket as calculateTax().
     */
    /**
     * The active bands of this group, honouring any date filtering already done.
     *
     * getEffectiveGroups() eager-loads `brackets` already narrowed to the
     * bands in force on the payroll month. Reading the relation as
     * `$this->brackets()->...->get()` issues a FRESH query, which throws that
     * narrowing away and loads every band whatever its effective_from -- so a
     * band dated into the future, or one closed off last year, was still being
     * applied. The dates were stored, displayed, and quietly ignored.
     *
     * Using the loaded relation when there is one makes that filtering take
     * effect. When nothing was eager-loaded the dates cannot be known here, so
     * it falls back to every active band, exactly as before.
     */
    protected function bracketsInForce()
    {
        return $this->relationLoaded('brackets')
            ? $this->brackets->where('status', 1)
            : $this->brackets()->where('status', 1)->get();
    }

    public function applicableBracket($salary)
    {
        $bracket = null;
        foreach ($this->bracketsInForce() as $candidate) {
            if ($salary >= $candidate->min_amount) {
                if ($bracket === null || $candidate->min_amount >= $bracket->min_amount) {
                    $bracket = $candidate;
                }
            }
        }
        return $bracket;
    }
}
