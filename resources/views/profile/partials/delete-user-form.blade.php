<section class="flex flex-wrap items-center justify-between gap-4 rounded-2xl border border-rose-200 bg-rose-50 p-5 sm:p-7">
    <div>
        <h2 class="text-lg font-bold text-rose-900">Hapus akun</h2>
        <p class="mt-1 text-sm leading-6 text-rose-950">Penghapusan akun bersifat permanen. Akun yang memiliki saldo atau riwayat finansial tidak dapat dihapus langsung dan harus melalui penutupan oleh admin.</p>
        <x-input-error :messages="$errors->userDeletion->get('account')" class="mt-2" />
    </div>
    <button type="button" class="min-h-11 rounded-xl border border-rose-700 bg-white px-5 text-sm font-bold text-rose-800 hover:bg-rose-100"
        x-data x-on:click="$dispatch('open-modal', 'confirm-user-deletion')">Hapus akun</button>

    <x-modal name="confirm-user-deletion" :show="$errors->userDeletion->isNotEmpty()" maxWidth="md" focusable>
        <form method="post" action="{{ route('profile.destroy') }}" class="p-6" role="dialog" aria-modal="true" aria-labelledby="delete-title">
            @csrf
            @method('delete')
            <h2 id="delete-title" class="text-xl font-bold">Hapus akun secara permanen?</h2>
            <p class="mt-2 text-sm leading-6 text-slate-600">Tindakan ini tidak bisa dibatalkan. Masukkan kata sandi untuk mengonfirmasi penghapusan.</p>
            <x-input-error :messages="$errors->userDeletion->get('account')" class="mt-3" />
            <div class="mt-5">
                <x-input-label for="delete-password" value="Kata sandi saat ini" />
                <x-text-input id="delete-password" name="password" type="password" class="mt-2 block w-full" autocomplete="current-password" required />
                <x-input-error :messages="$errors->userDeletion->get('password')" class="mt-2" />
            </div>
            <div class="mt-6 flex flex-wrap justify-end gap-3">
                <button type="button" class="min-h-11 rounded-xl border border-slate-300 px-4 font-semibold hover:bg-slate-50" x-on:click="$dispatch('close')">Batal</button>
                <button type="submit" class="min-h-11 rounded-xl bg-rose-700 px-4 font-semibold text-white hover:bg-rose-800">Hapus akun</button>
            </div>
        </form>
    </x-modal>
</section>
