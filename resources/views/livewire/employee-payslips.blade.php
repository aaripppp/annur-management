@php
    $formatRupiah = static function (int|float|string $amount): string {
        $numeric = (float) $amount;

        if (fmod($numeric, 1.0) === 0.0) {
            return 'Rp '.number_format((int) round($numeric), 0, ',', '.');
        }

        return 'Rp '.rtrim(rtrim(number_format($numeric, 2, ',', '.'), '0'), ',');
    };

    $formatNumericAmount = static function (int|float|string $amount) use ($formatRupiah): string {
        return (string) preg_replace('/^Rp\s+/', '', $formatRupiah($amount));
    };

    $formatPeriod = static function (int $month, int $year): string {
        $months = [1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April', 5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus', 9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember'];

        return ($months[$month] ?? $month).' '.$year;
    };

    $formatDateRange = static function ($start, $end): string {
        if (! $start || ! $end) {
            return '-';
        }

        $months = [1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr', 5 => 'Mei', 6 => 'Jun', 7 => 'Jul', 8 => 'Agu', 9 => 'Sep', 10 => 'Okt', 11 => 'Nov', 12 => 'Des'];
        $format = static function ($date) use ($months): string {
            $parsed = \Illuminate\Support\Carbon::parse($date);

            return $parsed->format('d').' '.($months[$parsed->month] ?? $parsed->format('M')).' '.$parsed->format('Y');
        };

        return $format($start).' – '.$format($end);
    };
@endphp

<div class="emp-payroll-page" data-employee-chrome="canvas" x-data="{ showIncome: false, toggleIncome() { this.showIncome = ! this.showIncome; } }">
    <header class="emp-payroll-header">
        <div>
            <h1>Penghasilan</h1>
            <p>Informasi penghasilan Anda.</p>
        </div>
    </header>

    <div class="emp-income-tabs" role="tablist" aria-label="Jenis slip penghasilan">
        <button
            type="button"
            wire:click="selectTab('payroll')"
            role="tab"
            aria-selected="{{ $activeTab === 'payroll' ? 'true' : 'false' }}"
            class="emp-income-tabs__tab {{ $activeTab === 'payroll' ? 'is-active' : '' }}"
            data-testid="income-tab-payroll"
        >
            Slip Gaji
        </button>
        <button
            type="button"
            wire:click="selectTab('thr')"
            role="tab"
            aria-selected="{{ $activeTab === 'thr' ? 'true' : 'false' }}"
            class="emp-income-tabs__tab {{ $activeTab === 'thr' ? 'is-active' : '' }}"
            data-testid="income-tab-thr"
        >
            Slip THR
        </button>
    </div>

    @if ($activeTab === 'thr')
        @if ($latestPublishedThrSlip)
            <section class="emp-income-card" data-testid="thr-latest-card">
                <div class="emp-income-card__top">
                    <div class="emp-income-card__brand">
                        <img src="{{ asset('images/annur_logo2.png') }}" alt="Logo Annur">
                        <p>annur<span>.</span></p>
                    </div>
                    <span class="emp-income-card__icon" aria-hidden="true">
                        <svg xmlns="http://www.w3.org/2000/svg" width="23" height="23" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M6 2v20l2-2 2 2 2-2 2 2 2-2 2 2 2-2 2 2V2l-2 2-2-2-2 2-2-2-2 2-2-2-2 2z"/><path d="M16 8h-6"/><path d="M16 12h-6"/><path d="M13 16h-3"/></svg>
                    </span>
                </div>
                <div class="emp-income-card__body">
                    <p class="emp-income-card__label">THR TERBARU</p>
                    <p class="emp-income-card__amount">
                        <span class="emp-income-card__currency">Rp</span>
                        <span x-show="showIncome" x-cloak class="emp-income-card__amount-visible">{{ $formatNumericAmount($latestPublishedThrSlip->total_amount) }}</span>
                        <span x-show="! showIncome" class="emp-income-card__amount-masked" aria-label="Nominal disembunyikan">
                            @for ($dot = 0; $dot < 7; $dot++)
                                <span aria-hidden="true"></span>
                            @endfor
                        </span>
                        <button
                            type="button"
                            x-on:click="toggleIncome()"
                            :aria-label="showIncome ? 'Sembunyikan nominal' : 'Tampilkan nominal'"
                            :aria-pressed="showIncome.toString()"
                            class="emp-income-card__visibility-toggle"
                        >
                            <span x-show="! showIncome" class="material-symbols-outlined text-[20px]" aria-hidden="true">visibility_off</span>
                            <span x-show="showIncome" x-cloak class="material-symbols-outlined text-[20px]" aria-hidden="true">visibility</span>
                        </button>
                    </p>
                    <p class="emp-income-card__period">Tahun {{ $latestPublishedThrSlip->period_year }}</p>
                </div>
                <a href="{{ route('employee.thr-slips.show', $latestPublishedThrSlip) }}" wire:navigate class="emp-income-card__action">
                    <span>Lihat Slip THR</span>
                    <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M7 17 17 7"/><path d="M7 7h10v10"/></svg>
                </a>
                <svg class="emp-income-card__curve" viewBox="0 0 380 100" fill="none" preserveAspectRatio="none" aria-hidden="true"><path d="M-8 76C80 24 157 105 246 54C298 24 343 21 392 39" stroke="currentColor" stroke-width="1.2"/><path d="M-12 92C72 46 163 116 252 70C311 40 351 37 394 52" stroke="currentColor" stroke-width=".8"/></svg>
            </section>
        @else
            <section class="emp-payroll-empty emp-payroll-empty--featured" data-testid="thr-latest-card">
                <span class="emp-payroll-empty__icon" aria-hidden="true">
                    <svg xmlns="http://www.w3.org/2000/svg" width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M6 2v4"/><path d="M18 2v4"/><path d="M6 18H4a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5"/><path d="M16 19h6"/><path d="M19 16v6"/></svg>
                </span>
                <h2>Belum ada slip THR</h2>
                <p>Belum ada slip THR yang diterbitkan untuk ditampilkan.</p>
            </section>
        @endif

        <section class="emp-payroll-history">
            <div class="emp-payroll-section-head">
                <div>
                    <h2>Riwayat THR</h2>
                    <p>Slip THR yang telah diterbitkan.</p>
                </div>
                <div class="emp-payroll-filter">
                    <label for="thr-year-filter">Tahun</label>
                    <select id="thr-year-filter" wire:model.live="selectedThrYear" data-testid="thr-year-filter">
                        @forelse ($availableYears as $year)
                            <option value="{{ $year }}">{{ $year }}</option>
                        @empty
                            <option value="{{ now(config('app.timezone', 'Asia/Jakarta'))->year }}">{{ now(config('app.timezone', 'Asia/Jakarta'))->year }}</option>
                        @endforelse
                    </select>
                </div>
            </div>

            <div class="emp-payroll-list" data-testid="thr-history-list">
                @forelse ($thrSlips as $thrSlip)
                    <a href="{{ route('employee.thr-slips.show', $thrSlip) }}" wire:navigate wire:key="employee-thr-slip-{{ $thrSlip->id }}" data-testid="thr-history-card-{{ $thrSlip->id }}" class="emp-payroll-list__item">
                        <span class="emp-payroll-list__icon" aria-hidden="true">
                            <svg xmlns="http://www.w3.org/2000/svg" width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6"/><path d="M16 13H8"/><path d="M16 17H8"/><path d="M10 9H8"/></svg>
                        </span>
                        <span class="emp-payroll-list__copy">
                            <strong>THR {{ $thrSlip->period_year }}</strong>
                            <small>Tahun THR {{ $thrSlip->period_year }}</small>
                        </span>
                        <span class="emp-payroll-list__value">
                            <span x-show="showIncome" x-cloak>{{ $formatRupiah($thrSlip->total_amount) }}</span>
                            <span x-show="! showIncome" class="emp-payroll-list__masked">Rp <span>•••••••</span></span>
                        </span>
                        <svg class="emp-payroll-list__chevron" xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="m9 18 6-6-6-6"/></svg>
                    </a>
                @empty
                    <div class="emp-payroll-empty" data-testid="thr-empty-state">
                        <span class="emp-payroll-empty__icon" aria-hidden="true">
                            <svg xmlns="http://www.w3.org/2000/svg" width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M4 2v20l2-2 2 2 2-2 2 2 2-2 2 2 2-2 2 2V2l-2 2-2-2-2 2-2-2-2 2-2-2-2 2z"/><path d="M16 8h-6"/><path d="M16 12h-6"/><path d="M13 16h-3"/></svg>
                        </span>
                        <h3>{{ $availableYears === [] ? 'Belum ada slip THR' : 'Tidak ada riwayat THR pada tahun yang dipilih' }}</h3>
                        <p>{{ $availableYears === [] ? 'Belum ada slip THR yang diterbitkan untuk ditampilkan pada riwayat.' : 'Pilih tahun lain untuk melihat riwayat slip THR.' }}</p>
                    </div>
                @endforelse
            </div>

            @if ($thrSlips->hasPages())
                <div class="emp-payroll-pagination">{{ $thrSlips->links() }}</div>
            @endif
        </section>
    @else
        @if ($latestPublishedSlip)
            <section class="emp-income-card" data-testid="payslip-latest-card">
                <div class="emp-income-card__top">
                    <div class="emp-income-card__brand">
                        <img src="{{ asset('images/annur_logo2.png') }}" alt="Logo Annur">
                        <p>annur<span>.</span></p>
                    </div>
                    <span class="emp-income-card__icon" aria-hidden="true">
                        <svg xmlns="http://www.w3.org/2000/svg" width="23" height="23" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M19 7V4a1 1 0 0 0-1-1H5a2 2 0 0 0 0 4h15a1 1 0 0 1 1 1v4h-3a2 2 0 0 0 0 4h3v4a1 1 0 0 1-1 1H5a2 2 0 0 1-2-2V5"/><path d="M16 12h5"/></svg>
                    </span>
                </div>
                <div class="emp-income-card__body">
                    <p class="emp-income-card__label">PENGHASILAN TERAKHIR</p>
                    <p class="emp-income-card__amount">
                        <span class="emp-income-card__currency">Rp</span>
                        <span x-show="showIncome" x-cloak class="emp-income-card__amount-visible">{{ $formatNumericAmount($latestPublishedSlip->net_amount) }}</span>
                        <span x-show="! showIncome" class="emp-income-card__amount-masked" aria-label="Nominal disembunyikan">
                            @for ($dot = 0; $dot < 7; $dot++)
                                <span aria-hidden="true"></span>
                            @endfor
                        </span>
                        <button
                            type="button"
                            x-on:click="toggleIncome()"
                            :aria-label="showIncome ? 'Sembunyikan nominal' : 'Tampilkan nominal'"
                            :aria-pressed="showIncome.toString()"
                            class="emp-income-card__visibility-toggle"
                        >
                            <span x-show="! showIncome" class="material-symbols-outlined text-[20px]" aria-hidden="true">visibility_off</span>
                            <span x-show="showIncome" x-cloak class="material-symbols-outlined text-[20px]" aria-hidden="true">visibility</span>
                        </button>
                    </p>
                    <p class="emp-income-card__period">{{ $formatPeriod((int) $latestPublishedSlip->period_month, (int) $latestPublishedSlip->period_year) }}</p>
                    <p class="emp-income-card__dates">{{ $formatDateRange($latestPublishedSlip->period_start_date, $latestPublishedSlip->period_end_date) }}</p>
                </div>
                <a href="{{ route('employee.payslips.show', $latestPublishedSlip) }}" wire:navigate class="emp-income-card__action">
                    <span>Lihat Slip Gaji</span>
                    <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M7 17 17 7"/><path d="M7 7h10v10"/></svg>
                </a>
                <svg class="emp-income-card__curve" viewBox="0 0 380 100" fill="none" preserveAspectRatio="none" aria-hidden="true"><path d="M-8 76C80 24 157 105 246 54C298 24 343 21 392 39" stroke="currentColor" stroke-width="1.2"/><path d="M-12 92C72 46 163 116 252 70C311 40 351 37 394 52" stroke="currentColor" stroke-width=".8"/></svg>
            </section>
        @else
            <section class="emp-payroll-empty emp-payroll-empty--featured" data-testid="payslip-latest-card">
                <span class="emp-payroll-empty__icon" aria-hidden="true">
                    <svg xmlns="http://www.w3.org/2000/svg" width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M6 2v4"/><path d="M18 2v4"/><path d="M6 18H4a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5"/><path d="M16 19h6"/><path d="M19 16v6"/></svg>
                </span>
                <h2>Belum ada slip gaji</h2>
                <p>Belum ada slip gaji yang diterbitkan. Slip akan tersedia setelah administrasi memublikasikannya.</p>
            </section>
        @endif

        <section class="emp-payroll-history">
            <div class="emp-payroll-section-head">
                <div>
                    <h2>Riwayat Gaji</h2>
                    <p>Slip yang telah diterbitkan.</p>
                </div>
                <div class="emp-payroll-filter">
                    <label for="payslip-year-filter">Tahun</label>
                    <select id="payslip-year-filter" wire:model.live="selectedYear" data-testid="payslip-year-filter">
                        @forelse ($availableYears as $year)
                            <option value="{{ $year }}">{{ $year }}</option>
                        @empty
                            <option value="{{ now(config('app.timezone', 'Asia/Jakarta'))->year }}">{{ now(config('app.timezone', 'Asia/Jakarta'))->year }}</option>
                        @endforelse
                    </select>
                </div>
            </div>

            <div class="emp-payroll-list" data-testid="payslip-history-list">
                @forelse ($payslips as $payslip)
                    <a href="{{ route('employee.payslips.show', $payslip) }}" wire:navigate wire:key="employee-payslip-{{ $payslip->id }}" data-testid="payslip-history-card-{{ $payslip->id }}" class="emp-payroll-list__item">
                        <span class="emp-payroll-list__icon" aria-hidden="true">
                            <svg xmlns="http://www.w3.org/2000/svg" width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6"/><path d="M16 13H8"/><path d="M16 17H8"/><path d="M10 9H8"/></svg>
                        </span>
                        <span class="emp-payroll-list__copy">
                            <strong>{{ $formatPeriod((int) $payslip->period_month, (int) $payslip->period_year) }}</strong>
                            <small>{{ $formatDateRange($payslip->period_start_date, $payslip->period_end_date) }}</small>
                        </span>
                        <span class="emp-payroll-list__value">
                            <span x-show="showIncome" x-cloak>{{ $formatRupiah($payslip->net_amount) }}</span>
                            <span x-show="! showIncome" class="emp-payroll-list__masked">Rp <span>•••••••</span></span>
                        </span>
                        <svg class="emp-payroll-list__chevron" xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="m9 18 6-6-6-6"/></svg>
                    </a>
                @empty
                    <div class="emp-payroll-empty" data-testid="payslip-empty-state">
                        <span class="emp-payroll-empty__icon" aria-hidden="true">
                            <svg xmlns="http://www.w3.org/2000/svg" width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M4 2v20l2-2 2 2 2-2 2 2 2-2 2 2 2-2 2 2V2l-2 2-2-2-2 2-2-2-2 2-2-2-2 2z"/><path d="M16 8h-6"/><path d="M16 12h-6"/><path d="M13 16h-3"/></svg>
                        </span>
                        <h3>{{ $availableYears === [] ? 'Belum ada slip gaji' : 'Tidak ada riwayat pada tahun yang dipilih' }}</h3>
                        <p>{{ $availableYears === [] ? 'Belum ada slip gaji yang diterbitkan untuk ditampilkan pada riwayat.' : 'Pilih tahun lain untuk melihat riwayat slip gaji.' }}</p>
                    </div>
                @endforelse
            </div>

            @if ($payslips->hasPages())
                <div class="emp-payroll-pagination">{{ $payslips->links() }}</div>
            @endif
        </section>
    @endif
</div>
