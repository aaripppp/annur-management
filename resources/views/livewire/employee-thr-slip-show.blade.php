<div class="emp-payroll-page emp-payroll-detail" data-testid="employee-thr-slip-detail" data-employee-chrome="canvas">
    <header class="emp-payroll-detail__header">
        <a href="{{ route('employee.payslips.index', ['tab' => 'thr']) }}" wire:navigate data-testid="thr-slip-back-button" class="emp-payroll-back" aria-label="Kembali ke penghasilan">
            <svg xmlns="http://www.w3.org/2000/svg" width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m15 18-6-6 6-6"/></svg>
        </a>
        <div>
            <h1>Detail Slip THR</h1>
        </div>
    </header>

    <section class="emp-income-card emp-income-card--detail" data-testid="thr-slip-summary-card">
        <div class="emp-income-card__top">
            <div class="emp-income-card__brand">
                <img src="{{ asset('images/annur_logo2.png') }}" alt="Logo Annur">
                <p>annur<span>.</span></p>
            </div>
            <span class="emp-income-card__icon" aria-hidden="true">
                <svg xmlns="http://www.w3.org/2000/svg" width="23" height="23" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M4 2v20l2-2 2 2 2-2 2 2 2-2 2 2 2-2 2 2V2l-2 2-2-2-2 2-2-2-2 2-2-2-2 2z"/><path d="M16 8h-6"/><path d="M16 12H8"/><path d="M13 16h-3"/></svg>
            </span>
        </div>
        <div class="emp-income-card__body">
            <p class="emp-income-card__label">TOTAL THR</p>
            <p class="emp-income-card__amount">{{ $slip['total']['formatted'] }}</p>
            <p class="emp-income-card__period">{{ $slip['period']['label'] }}</p>
        </div>
        <svg class="emp-income-card__curve" viewBox="0 0 380 100" fill="none" preserveAspectRatio="none" aria-hidden="true"><path d="M-8 76C80 24 157 105 246 54C298 24 343 21 392 39" stroke="currentColor" stroke-width="1.2"/><path d="M-12 92C72 46 163 116 252 70C311 40 351 37 394 52" stroke="currentColor" stroke-width=".8"/></svg>
    </section>

    <section class="emp-slip-breakdown" aria-label="Rincian THR">
        <div class="emp-slip-breakdown__head">
            <div>
                <h2>Rincian THR</h2>
                <p>Komponen THR tahun {{ $slip['period']['year'] }}.</p>
            </div>
        </div>

        <article class="emp-slip-components emp-slip-components--earning" data-testid="thr-slip-components">
            <div class="emp-slip-components__body">
                <div class="emp-slip-components__list">
                    @foreach ($slip['components'] as $component)
                        <div wire:key="employee-thr-slip-component-{{ $component['key'] }}" class="emp-slip-component">
                            <div class="emp-slip-component__copy">
                                <p>{{ $component['name'] }}</p>
                            </div>
                            <strong>{{ $component['amount_formatted'] }}</strong>
                        </div>
                    @endforeach
                </div>
                <div class="emp-slip-components__total">
                    <span>Total THR</span>
                    <strong>{{ $slip['total']['formatted'] }}</strong>
                </div>
            </div>
        </article>
    </section>

    <a href="{{ route('employee.thr-slips.pdf', $slip['transaction_id']) }}" data-testid="thr-slip-download-pdf" class="emp-slip-download">
        <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><path d="m7 10 5 5 5-5"/><path d="M12 15V3"/></svg>
        <span>Unduh Slip THR PDF</span>
    </a>
</div>
