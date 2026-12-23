<div
    x-data="{ show: false, loading: false, request: 0 }"
    x-on:exam-eligibility-detail:open.window="
        const studentId = Number($event.detail?.studentId || 0);
        const academicYearId = Number($event.detail?.academicYearId || 0);
        if (!studentId) return;
        show = true;
        loading = true;
        const token = ++request;
        $wire.load(studentId, academicYearId || null)
            .then(() => {
                if (token !== request) return;
                loading = false;
                if (!$wire.detail || !$wire.detail.student_id) {
                    show = false;
                }
            })
            .catch(() => {
                if (token !== request) return;
                loading = false;
                show = false;
            });
    "
    x-cloak
>
    <div x-show="show" class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-3 md:p-6" x-on:click.self="if (!loading) { show = false; request++; }">
        <div class="flex max-h-[92vh] w-full max-w-6xl flex-col overflow-hidden rounded-2xl bg-surface-container-lowest shadow-2xl" x-on:click.stop>
            <div class="flex items-start justify-between border-b border-outline-variant px-5 py-4 md:px-7">
                <div class="min-w-0">
                    <p class="text-label-md uppercase tracking-wider text-primary">Detail Kelayakan</p>
                    <h2 class="text-headline-sm text-on-surface" x-show="!loading && $wire.detail?.student_name">{{ $detail['student_name'] ?? '' }}</h2>
                    <p class="text-body-sm text-on-surface-variant" x-show="!loading && $wire.detail?.student_name">
                        {{ $detail['school_level'] ?? '' }} / {{ $detail['class_name'] ?? '' }} · {{ $detail['exam_name'] ?? '' }} · Tahun Ajaran {{ $detail['academic_year'] ?? '' }}
                    </p>
                    <div x-show="loading" class="mt-2 h-6 w-48 animate-pulse rounded bg-surface-container-high"></div>
                    <div x-show="loading" class="mt-2 h-4 w-72 animate-pulse rounded bg-surface-container-high"></div>
                </div>
                <button type="button" x-on:click="show = false; request++; loading = false;" aria-label="Tutup detail kelayakan" class="rounded-full p-2 hover:bg-surface-container-low focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary/40">
                    <span class="material-symbols-outlined">close</span>
                </button>
            </div>

            <div class="overflow-y-auto p-5 md:p-7">
                <div x-show="loading" class="space-y-4" aria-live="polite">
                    <div class="grid gap-4 md:grid-cols-[220px_1fr]">
                        <div class="h-32 animate-pulse rounded-2xl bg-surface-container-high"></div>
                        <div class="h-32 animate-pulse rounded-2xl bg-surface-container-high"></div>
                    </div>
                    <div class="h-52 animate-pulse rounded-2xl bg-surface-container-high"></div>
                </div>

                @if ($detail !== [] && isset($detail['student_id']))
                    <div x-show="!loading">
                        <div class="mb-6 grid gap-4 md:grid-cols-[220px_1fr]">
                            <div class="rounded-2xl p-5 {{ $detail['is_eligible'] ? 'bg-secondary-container text-on-secondary-container' : 'bg-error-container text-on-error-container' }}"><span class="material-symbols-outlined text-3xl">{{ $detail['is_eligible'] ? 'verified' : 'pending_actions' }}</span><p class="mt-3 text-title-lg">{{ $detail['is_eligible'] ? 'Memenuhi' : 'Belum Memenuhi' }}</p><p class="text-body-sm">{{ $detail['satisfied_count'] }}/{{ $detail['applicable_count'] }} kewajiban terpenuhi</p></div>
                            @if (! $detail['is_eligible'] && ($detail['unmet_reasons'] ?? []))
                                <div class="rounded-2xl border border-error/30 bg-error-container/30 p-5"><h3 class="mb-2 text-label-lg text-error">Yang perlu diselesaikan</h3><ul class="space-y-2 text-body-sm text-on-surface">@foreach ($detail['unmet_reasons'] as $reason)<li class="flex gap-2"><span class="material-symbols-outlined text-[18px] text-error">arrow_right</span><span>{{ $reason }}</span></li>@endforeach</ul></div>
                            @else
                                <div class="rounded-2xl border border-outline-variant p-5"><h3 class="text-label-lg text-on-surface">Semua persyaratan terpenuhi</h3><p class="mt-1 text-body-sm text-on-surface-variant">Perhitungan memakai alokasi pembayaran aktif pada StudentBill terkait.</p></div>
                            @endif
                        </div>

                        @if (!empty($detail['monthly_periods']))
                            <section class="mb-6 overflow-hidden rounded-2xl border border-outline-variant"><div class="border-b border-outline-variant bg-surface-container-low px-5 py-4"><h3 class="text-title-md">Matriks Bulanan</h3><p class="text-body-sm text-on-surface-variant">Setiap bulan dinilai mandiri; kelebihan bulan lain tidak dipindahkan.</p></div><div class="overflow-x-auto"><table class="min-w-max text-left"><thead class="text-label-sm text-on-surface-variant"><tr><th class="sticky left-0 z-10 min-w-48 bg-surface-container-lowest px-4 py-3">Jenis Pembayaran</th>@foreach ($detail['monthly_periods'] as $period)<th class="min-w-36 px-4 py-3 text-center">{{ $period['label'] }}</th>@endforeach</tr></thead><tbody class="divide-y divide-outline-variant">@foreach ($detail['monthly_rows'] as $row)<tr><td class="sticky left-0 bg-surface-container-lowest px-4 py-3 font-label-md">{{ $row['payment_type_name'] }}</td>@foreach ($detail['monthly_periods'] as $period)@php $cell = $row['periods'][$period['key']] ?? null; @endphp<td class="px-4 py-3 text-center">@if ($cell)<span class="inline-flex rounded-full px-2.5 py-1 text-label-sm {{ $cell['status'] === 'pass' ? 'bg-secondary-container text-on-secondary-container' : ($cell['status'] === 'not_applicable' ? 'bg-surface-container-high text-on-surface-variant' : 'bg-error-container text-on-error-container') }}">{{ $cell['status_label'] }}</span><p class="mt-1 font-numeric-data text-body-sm">{{ number_format($cell['percentage'], 2, ',', '.') }}%</p>@else<span class="text-outline">-</span>@endif</td>@endforeach</tr>@endforeach</tbody></table></div></section>
                        @endif

                         @if (!empty($detail['non_monthly_requirements']))
                             <section class="overflow-hidden rounded-2xl border border-outline-variant"><div class="border-b border-outline-variant bg-surface-container-low px-5 py-4"><h3 class="text-title-md">Tahunan dan Satu Kali</h3></div><div class="divide-y divide-outline-variant">@foreach ($detail['non_monthly_requirements'] as $item)<div class="grid gap-3 px-5 py-4 sm:grid-cols-[1fr_auto_auto] sm:items-center"><div>@if ($item['is_pooled'])<p class="text-xs font-semibold uppercase tracking-wide text-primary">Syarat Gabungan</p>@endif<p class="font-label-lg">{{ $item['payment_type_name'] }}</p><p class="text-body-sm text-on-surface-variant">Target Rp {{ number_format($item['target'], 2, ',', '.') }} · Dibayar Rp {{ number_format($item['paid'], 2, ',', '.') }} · Minimum Rp {{ number_format($item['required_amount'], 2, ',', '.') }}</p>@if (! empty($item['bill_results']))<ul class="mt-2 space-y-1 text-xs text-on-surface-variant">@foreach ($item['bill_results'] as $billResult)<li>{{ $billResult['period_label'] }}: target Rp {{ number_format($billResult['target'], 2, ',', '.') }}, dibayar Rp {{ number_format($billResult['paid'], 2, ',', '.') }}</li>@endforeach</ul>@endif</div><p class="font-numeric-data text-label-lg">{{ number_format($item['percentage'], 2, ',', '.') }}%</p><span class="w-fit rounded-full px-3 py-1 text-label-sm {{ $item['status'] === 'pass' ? 'bg-secondary-container text-on-secondary-container' : ($item['status'] === 'not_applicable' ? 'bg-surface-container-high text-on-surface-variant' : 'bg-error-container text-on-error-container') }}">{{ $item['status_label'] }}</span></div>@endforeach</div></section>
                        @endif
                    </div>
                @endif
            </div>
        </div>
    </div>
</div>
