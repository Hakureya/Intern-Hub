{{--
    Tab tugas harian di daftar log pekerjaan: "Semua" (pencatatan + lanjutan), "Dicatat setelah selesai" (tanpa progres harian)
    dan "Dicatat bertahap" (dengan progres harian).
    Param: $route (nama route daftar), $tq (filter yang ikut terbawa), $kind (all|record|children), $kindCounts.
--}}
<div class="wl-kindtabs">
    @foreach (['all' => 'Semua'] + \App\Models\WorkTask::KIND_LABELS as $key => $label)
        <a class="wl-kindtab {{ $kind === $key ? 'is-active' : '' }}" href="{{ route($route, $tq + ['type' => 'daily', 'kind' => $key]) }}">
            <i class="mdi {{ ['all' => 'mdi-format-list-bulleted', 'record' => 'mdi-pencil-box-outline', 'children' => 'mdi-calendar-multiple-check'][$key] }}"></i> {{ $label }} <small>{{ $kindCounts[$key] ?? 0 }}</small></a>
    @endforeach
</div>
