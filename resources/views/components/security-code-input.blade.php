@props(['name' => 'pin', 'label' => 'PIN keamanan'])
<label class="reseller-field">
    {{ $label }}
    <input type="password" name="{{ $name }}" inputmode="numeric" minlength="6" maxlength="6" autocomplete="off" pattern="[0-9]{6}" required placeholder="6 angka">
</label>
