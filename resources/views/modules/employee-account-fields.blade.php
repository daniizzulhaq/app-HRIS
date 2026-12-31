@php($loginAccount = $linkedAccount ?? null)
@php($ownAccount = $loginAccount && $loginAccount->id === auth()->id())
<div class="full-width form-intro"><span class="stat-icon purple"><x-icon name="shield" /></span><div><h2>Akun login &amp; hak akses</h2><p>Email di atas digunakan sebagai email login. Pilih role akun yang sesuai dengan tugas pengguna.</p></div></div>
<label for="field-account-role">Role akun <span class="required">*</span>
<select name="account_role" id="field-account-role" required @disabled($ownAccount)>
@foreach(\App\Support\Access::ROLES as $role => $label)<option value="{{ $role }}" @selected(old('account_role', $loginAccount?->role ?? 'employee') === $role)>{{ $label }}</option>@endforeach
</select>
@if($ownAccount)<small class="muted">Role akun Anda sendiri tetap dipertahankan.</small>@endif
@error('account_role')<small class="field-error">{{ $message }}</small>@enderror
</label>
@if(!$ownAccount)
<label for="field-account-password">{{ $loginAccount ? 'Password baru (opsional)' : 'Password awal (opsional)' }}
<input type="password" name="password" id="field-account-password" autocomplete="new-password" minlength="12" maxlength="100">
<small class="muted">{{ $loginAccount ? 'Kosongkan untuk mempertahankan password saat ini.' : 'Kosongkan untuk memakai password awal: password.' }} Jika diisi, minimal 12 karakter.</small>
@error('password')<small class="field-error">{{ $message }}</small>@enderror
</label>
<label for="field-account-password-confirmation">Konfirmasi password
<input type="password" name="password_confirmation" id="field-account-password-confirmation" autocomplete="new-password" minlength="12" maxlength="100">
</label>
@else
<p class="muted">Ubah password akun Anda melalui <a class="text-link" href="/profile">Profil saya → Keamanan akun</a>.</p>
@endif
