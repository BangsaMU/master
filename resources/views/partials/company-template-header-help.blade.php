{{--
    Bantuan isian Template Header di kartu Template JSON form company (tema master, master_tabler, master_meridian), dari
    MasterCrudConfig.COMPANY_TEMPLATE_HEADERS: per App Code yang punya daftar satu <datalist> (hanya bila template bisa
    diubah di sini) + satu blok teks. Semua tersembunyi sampai partials.company-template-script memasang yang cocok dengan
    App Code Key terpilih; App Code tanpa daftar = tanpa bantuan. Isian tetap teks bebas.
    Variabel: $headerOptions (App Code => [nama template => keterangan]), $templateEditable, $helpClass (kelas teks per tema).
--}}
@php
    $headerOptions = $headerOptions ?? \Bangsamu\Master\Support\CompanyTemplate::headerOptions();
    $templateEditable = $templateEditable ?? false;
@endphp
@foreach ($headerOptions as $headerApp => $headerChoices)
    @if ($templateEditable)
        <datalist id="template_header_list_{{ $loop->index }}" class="template-header-list" data-app-code="{{ $headerApp }}">
            @foreach ($headerChoices as $headerName => $headerDescription)
                <option value="{{ $headerName }}">{{ $headerDescription }}</option>
            @endforeach
        </datalist>
    @endif
    <div class="{{ $helpClass }} template-header-help" data-app-code="{{ $headerApp }}" style="display: none;">
        <div>Nama template yang tersedia:</div>
        @foreach ($headerChoices as $headerName => $headerDescription)
            <div><code>{{ $headerName }}</code> = {{ $headerDescription }}</div>
        @endforeach
        <div>Angka (bawaan 1), kosong, atau nama lain = aplikasi memakai header bawaan per kode company.</div>
    </div>
@endforeach
