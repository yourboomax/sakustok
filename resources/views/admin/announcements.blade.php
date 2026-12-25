<x-admin.layout title="Pengumuman">
    <x-admin.card title="Buat atau perbarui pengumuman">
        <p class="mb-4 text-sm text-slate-600">Pengumuman yang diterbitkan tampil di dashboard member. Isi dengan informasi jujur, tanpa janji harga atau ketersediaan.</p>
        <form method="POST" action="{{ route('admin.announcements.save') }}" class="grid gap-4 sm:grid-cols-2">
            @csrf
            <label class="block text-sm font-semibold sm:col-span-2">Judul
                <input name="title" maxlength="150" required value="{{ old('title') }}" class="mt-2 block min-h-11 w-full rounded-xl border-slate-300 text-sm font-normal">
            </label>
            <label class="block text-sm font-semibold sm:col-span-2">Isi
                <textarea name="body" rows="4" maxlength="5000" required class="mt-2 block w-full rounded-xl border-slate-300 text-sm font-normal">{{ old('body') }}</textarea>
            </label>
            <label class="block text-sm font-semibold">Tingkat
                <select name="level" required class="mt-2 block min-h-11 w-full rounded-xl border-slate-300 text-sm font-normal">
                    @foreach ($levels as $key => $label)<option value="{{ $key }}" @selected(old('level') === $key)>{{ $label }}</option>@endforeach
                </select>
            </label>
            <label class="block text-sm font-semibold">Aktif sampai (opsional)
                <input name="active_until" type="datetime-local" value="{{ old('active_until') }}" class="mt-2 block min-h-11 w-full rounded-xl border-slate-300 text-sm font-normal">
            </label>
            <label class="flex items-center gap-2 text-sm font-semibold sm:col-span-2"><input type="checkbox" name="is_published" value="1" @checked(old('is_published'))> Terbitkan sekarang</label>
            <div class="sm:col-span-2"><x-admin.button>Simpan</x-admin.button></div>
        </form>
    </x-admin.card>

    <x-admin.card title="Daftar pengumuman">
        <div class="divide-y text-sm">
            @forelse ($announcements as $announcement)
                <article class="py-4">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <h3 class="font-bold">{{ $announcement->title }}</h3>
                        <span class="rounded-full px-2 py-1 text-xs font-bold {{ $announcement->is_published ? 'bg-teal-100 text-teal-900' : 'bg-slate-100 text-slate-700' }}">
                            {{ $announcement->is_published ? 'Terbit' : 'Draf' }} · {{ $levels[$announcement->level] ?? $announcement->level }}
                        </span>
                    </div>
                    <p class="mt-1 whitespace-pre-line text-slate-700">{{ $announcement->body }}</p>
                    <p class="mt-2 text-xs text-slate-500">
                        {{ $announcement->author?->name ?? 'Sistem' }} ·
                        {{ $announcement->is_published && $announcement->published_at ? 'terbit '.$announcement->published_at->timezone('Asia/Jakarta')->format('d/m/Y H:i').' WIB' : 'belum terbit' }}
                        @if ($announcement->active_until) · aktif sampai {{ $announcement->active_until->copy()->timezone('Asia/Jakarta')->format('d/m/Y H:i') }} WIB @endif
                    </p>
                    <details class="mt-2">
                        <summary class="cursor-pointer text-xs font-bold text-indigo-700">Edit</summary>
                        <form method="POST" action="{{ route('admin.announcements.save', $announcement) }}" class="mt-3 grid gap-3 sm:grid-cols-2">
                            @csrf
                            <input name="title" maxlength="150" required value="{{ $announcement->title }}" class="block min-h-11 w-full rounded-xl border-slate-300 text-sm sm:col-span-2">
                            <textarea name="body" rows="3" maxlength="5000" required class="block w-full rounded-xl border-slate-300 text-sm sm:col-span-2">{{ $announcement->body }}</textarea>
                            <select name="level" class="block min-h-11 w-full rounded-xl border-slate-300 text-sm">
                                @foreach ($levels as $key => $label)<option value="{{ $key }}" @selected($announcement->level === $key)>{{ $label }}</option>@endforeach
                            </select>
                            <input name="active_until" type="datetime-local" value="{{ $announcement->active_until?->copy()->timezone('Asia/Jakarta')->format('Y-m-d\TH:i') }}" class="block min-h-11 w-full rounded-xl border-slate-300 text-sm">
                            <label class="flex items-center gap-2 text-sm font-semibold"><input type="checkbox" name="is_published" value="1" @checked($announcement->is_published)> Terbit</label>
                            <div><x-admin.button>Simpan perubahan</x-admin.button></div>
                        </form>
                    </details>
                </article>
            @empty
                <p class="py-4 text-slate-600">Belum ada pengumuman.</p>
            @endforelse
        </div>
        {{ $announcements->links() }}
    </x-admin.card>
</x-admin.layout>
