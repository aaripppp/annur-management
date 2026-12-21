<div class="emp-payroll-page emp-payroll-detail" data-testid="employee-payslip-detail" data-employee-chrome="canvas">
    <header class="emp-payroll-detail__header">
        <a href="{{ route('employee.payslips.index') }}" wire:navigate data-testid="payslip-back-button" class="emp-payroll-back" aria-label="Kembali ke riwayat slip gaji">
            <svg xmlns="http://www.w3.org/2000/svg" width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m15 18-6-6 6-6"/></svg>
        </a>
        <div>
            <h1>Detail Slip Gaji</h1>
        </div>
    </header>

    <section class="emp-income-card emp-income-card--detail" data-testid="payslip-summary-card">
        <div class="emp-income-card__top">
            <div class="emp-income-card__brand">
                <img src="{{ asset('images/annur_logo2.png') }}" alt="Logo Annur">
                <p>annur<span>.</span></p>
            </div>
            <span class="emp-income-card__icon" aria-hidden="true">
                <svg xmlns="http://www.w3.org/2000/svg" width="23" height="23" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M4 2v20l2-2 2 2 2-2 2 2 2-2 2 2 2-2 2 2V2l-2 2-2-2-2 2-2-2-2 2-2-2-2 2z"/><path d="M16 8h-6"/><path d="M16 12h-6"/><path d="M13 16h-3"/></svg>
            </span>
        </div>
        <div class="emp-income-card__body">
            <p class="emp-income-card__label">GAJI BERSIH</p>
            <p class="emp-income-card__amount">{{ $slip['totals']['net_formatted'] }}</p>
            <p class="emp-income-card__period">{{ $slip['period']['label'] }}</p>
        </div>
        <svg class="emp-income-card__curve" viewBox="0 0 380 100" fill="none" preserveAspectRatio="none" aria-hidden="true"><path d="M-8 76C80 24 157 105 246 54C298 24 343 21 392 39" stroke="currentColor" stroke-width="1.2"/><path d="M-12 92C72 46 163 116 252 70C311 40 351 37 394 52" stroke="currentColor" stroke-width=".8"/></svg>
    </section>

    <section class="emp-slip-summary" aria-label="Ringkasan penghasilan">
        <article class="emp-slip-summary__card emp-slip-summary__card--earning">
            <span aria-hidden="true"><svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="m17 7-10 10"/><path d="M17 17H7V7"/></svg></span>
            <p>Pendapatan</p>
            <strong>{{ $slip['totals']['earnings_formatted'] }}</strong>
        </article>
        <article class="emp-slip-summary__card emp-slip-summary__card--deduction">
            <span aria-hidden="true"><svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="m7 17 10-10"/><path d="M7 7h10v10"/></svg></span>
            <p>Potongan</p>
            <strong>{{ $slip['totals']['deductions_formatted'] }}</strong>
        </article>
    </section>

    <section x-data="{ showZero: false, earningsOpen: true, deductionsOpen: true }" class="emp-slip-breakdown">
        <div class="emp-slip-breakdown__head">
            <div><h2>Rincian Gaji</h2><p>Komponen pendapatan dan potongan.</p></div>
            <label class="emp-zero-toggle" data-testid="toggle-zero-components">
                <span>Komponen Rp 0</span>
                <button type="button" role="switch" :aria-checked="showZero.toString()" @click="showZero = !showZero" :class="showZero ? 'is-active' : ''">
                    <span></span>
                </button>
            </label>
        </div>

        @foreach ([['key' => 'earnings', 'title' => 'Pendapatan', 'accent' => 'earning', 'total' => $slip['totals']['earnings_formatted'], 'open' => 'earningsOpen'], ['key' => 'deductions', 'title' => 'Potongan', 'accent' => 'deduction', 'total' => $slip['totals']['deductions_formatted'], 'open' => 'deductionsOpen']] as $section)
            @php
                $items = $slip[$section['key']];
                $visibleCount = collect($items)->filter(fn (array $item): bool => $item['amount'] !== '0.00')->count();
            @endphp
            <article class="emp-slip-components emp-slip-components--{{ $section['accent'] }}" data-testid="payslip-section-{{ $section['key'] }}">
                <button type="button" class="emp-slip-components__toggle" @click="{{ $section['open'] }} = !{{ $section['open'] }}" :aria-expanded="{{ $section['open'] }}.toString()">
                    <span class="emp-slip-components__icon" aria-hidden="true">
                        @if ($section['key'] === 'earnings')
                            <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="m17 7-10 10"/><path d="M17 17H7V7"/></svg>
                        @else
                            <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="m7 17 10-10"/><path d="M7 7h10v10"/></svg>
                        @endif
                    </span>
                    <span class="emp-slip-components__title"><strong>{{ $section['title'] }}</strong><small>{{ count($items) }} komponen</small></span>
                    <span class="emp-slip-components__header-total">{{ $section['total'] }}</span>
                    <svg class="emp-slip-components__chevron" :class="{{ $section['open'] }} ? 'is-open' : ''" xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
                </button>

                <div x-show="{{ $section['open'] }}" x-cloak class="emp-slip-components__body">
                    <div class="emp-slip-components__list">
                        @forelse ($items as $item)
                            <div wire:key="payslip-detail-{{ $section['key'] }}-{{ $item['id'] }}" class="emp-slip-component" x-show="showZero || {{ $item['amount'] === '0.00' ? 'false' : 'true' }}">
                                <div class="emp-slip-component__copy">
                                    <p>{{ $item['name'] }}</p>
                                    @if ($item['calculation_label'] !== '—')
                                        <small>{{ $item['calculation_label'] }}</small>
                                    @endif
                                    @if ($item['is_adjusted'])
                                        <span class="emp-slip-adjusted">
                                            <svg xmlns="http://www.w3.org/2000/svg" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 21v-7"/><path d="M4 10V3"/><path d="M12 21v-9"/><path d="M12 8V3"/><path d="M20 21v-5"/><path d="M20 12V3"/><path d="M1 14h6"/><path d="M9 8h6"/><path d="M17 16h6"/></svg>
                                            Nominal disesuaikan
                                        </span>
                                    @endif
                                </div>
                                <strong>{{ $item['amount_formatted'] }}</strong>
                            </div>
                        @empty
                            <div class="emp-slip-components__empty">Tidak ada komponen {{ strtolower($section['title']) }}.</div>
                        @endforelse

                        @if (count($items) > 0)
                            <div x-show="!showZero && {{ $visibleCount }} === 0" x-cloak class="emp-slip-components__empty">Semua komponen bernilai Rp 0. Aktifkan “Komponen Rp 0” untuk menampilkan rincian.</div>
                        @endif
                    </div>
                    <div class="emp-slip-components__total"><span>Total {{ $section['title'] }}</span><strong>{{ $section['total'] }}</strong></div>
                </div>
            </article>
        @endforeach
    </section>

    <a href="{{ route('employee.payslips.pdf', $slip['payroll_id']) }}" data-testid="payslip-download-pdf" class="emp-slip-download">
        <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><path d="m7 10 5 5 5-5"/><path d="M12 15V3"/></svg>
        <span>Unduh Slip Gaji PDF</span>
    </a>
</div>
