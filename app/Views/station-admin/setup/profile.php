<?php
use App\Services\Checkout;
use App\Services\Workspace;
use App\UI\LiveForm as F;
use App\UI\UI as U;
require __DIR__ . '/common.php';
if (!is_array($setup) || !is_array($setup['station'] ?? null)) return;
$settingsTabs('/station-admin/settings');
$barangays = [];
foreach ($setup['barangays'] as $barangay) $barangays[(string) $barangay['id']] = $barangay['name'];
?>
<div class="mt-5 grid gap-5 xl:grid-cols-2">
<?php /* Feature [Station name]: Station profile form with the Station name field. */ ?>
<?php $start('settings/profile', 'profile', $station['profile_version']); ?>
<?= U::title('Station profile', 'store') ?>
<?= $field('Station name', 'name', $value('profile', 'name', $station['name']), 'text', ['required' => true, 'maxlength' => 100]) ?>
<?= $field('Contact person', 'contact_name', $value('profile', 'contact_name', $station['contact_name']), 'text', ['required' => true, 'maxlength' => 100]) ?>
<?= $field('Mobile number', 'phone', $value('profile', 'phone', $station['phone']), 'tel', ['required' => true, 'pattern' => '(09[0-9]{9}|\+639[0-9]{9})', 'maxlength' => 13, 'hint' => 'Use 09 followed by 9 digits, or +639 followed by 9 digits.']) ?>
<?= $field('Email address', 'email', $value('profile', 'email', $station['email']), 'email', ['maxlength' => 254]) ?>
<?= U::select('Barangay', 'barangay_id', ['' => 'Choose barangay'] + $barangays, (string) $value('profile', 'barangay_id', $station['barangay_id']), ['required' => true]) ?>
<?= U::textarea('Station address', 'address', (string) $value('profile', 'address', $station['address']), ['required' => true, 'maxlength' => 250]) ?>
<?= U::textarea('About the station', 'description', (string) $value('profile', 'description', $station['description']), ['maxlength' => 400]) ?>
<?= $save('Save profile') ?></form>
<?php $start('settings/location', 'location', $station['location_version'], [], ['data-station-location' => true, 'data-boundaries' => '/assets/data/hamtic-barangays.json', 'data-reverse' => '/station-admin/settings/reverse']); ?>
<?= U::title('Station location', 'pin') ?>
<p class="muted text-sm">Enter coordinates, choose a map pin, or use this device's location. The barangay is detected from the pin. Saving requires a pin within the Hamtic coordinate bounds.</p>
<div data-station-map class="h-80 overflow-hidden rounded-xl border border-line" role="region" aria-label="Station pin map"></div>
<div class="flex flex-wrap items-center gap-3"><?= U::btn('Use device location', '', 'secondary', 'pin', ['data-device-location' => true]) ?><span data-location-quality hidden></span></div>
<p data-location-status class="text-sm text-muted" role="status" aria-live="polite">Enter latitude and longitude below. Map and device controls require JavaScript.</p>
<?php /* Feature [Location detection]: Status line that says which barangay was detected for the station pin. */ ?>
<p data-barangay-status class="text-sm font-semibold text-water" role="status" aria-live="polite" hidden></p>
<div class="grid gap-4 sm:grid-cols-2">
<?= $field('Latitude', 'latitude', $value('location', 'latitude', $station['latitude']), 'number', ['required' => true, 'min' => '10.584854', 'max' => '10.746484', 'step' => 'any', 'inputmode' => 'decimal']) ?>
<?= $field('Longitude', 'longitude', $value('location', 'longitude', $station['longitude']), 'number', ['required' => true, 'min' => '121.961241', 'max' => '122.073730', 'step' => 'any', 'inputmode' => 'decimal']) ?>
</div>
<?= $save('Save location') ?></form>
<?php /* Feature [E-wallet payment]: One QR per wallet (GCash, Maya, GoTyme). Customers see only the wallets with a QR; with none, cash only. */
try {
    $wallets = Workspace::get()->load(static fn (Workspace $w): array => ['qr' => $w->wallets($w->stationId())])['qr'] ?? [];
} catch (RuntimeException) {
    $wallets = []; // preview mode has no live workspace
} ?>
<section class="panel space-y-4 p-4 md:p-5 xl:col-span-2">
<div class="flex flex-wrap items-center justify-between gap-3"><?= U::title('E-wallet payments', 'credit') ?><?= $wallets ? U::badge(count($wallets) . ' of ' . count(Checkout::WALLETS) . ' active', 'green') : U::badge('Cash only', 'gray') ?></div>
<p class="muted text-sm">Upload the QR of each wallet you use. Customers pick one at checkout, pay it, then send the reference number and a screenshot.</p>
<div class="grid gap-3 md:grid-cols-3"><?php foreach (Checkout::WALLETS as $key => $name): $qr = $wallets[$key] ?? null; ?>
<article class="flex flex-col rounded-xl border p-4 <?= $qr ? 'border-line bg-white' : 'border-dashed border-line bg-mist' ?>"><div class="flex items-center justify-between gap-2"><span class="flex items-center gap-2 font-semibold text-ink"><span class="title-icon"><?= U::icon('qr', 'size-5') ?></span><?= U::e($name) ?></span><?= $qr ? U::badge('Live', 'green') : U::badge('Not set', 'gray') ?></div>
<div class="my-4 flex justify-center"><div class="rounded-xl bg-white p-2 shadow-sm ring-1 ring-line"><?php if ($qr): ?><img src="<?= U::e($qr) ?>" alt="Your <?= U::e($name) ?> QR code" width="144" height="144" class="size-36 object-contain"><?php else: ?><div class="flex size-36 flex-col items-center justify-center gap-2 text-muted"><?= U::icon('qr', 'size-9') ?><span class="text-xs font-semibold">No QR yet</span></div><?php endif ?></div></div>
<?= F::open('/station-admin/settings/wallet', ['wallet' => $key], ['enctype' => 'multipart/form-data', 'class' => 'mt-auto']) ?><label for="qr-<?= U::e($key) ?>" class="btn <?= $qr ? 'btn-secondary' : 'btn-primary' ?> w-full cursor-pointer has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-water has-[:focus-visible]:ring-offset-2"><?= U::icon('upload', 'size-4.5 shrink-0') ?><span><?= $qr ? 'Replace QR' : 'Upload QR' ?></span><input type="file" id="qr-<?= U::e($key) ?>" name="qr_image" accept="image/*" required class="sr-only" data-crop-qr="#qr-crop-dialog" data-wallet-name="<?= U::e($name) ?>"></label>
<noscript><?= U::btn('Save ' . $name . ' QR', '', 'primary', 'check', ['type' => 'submit', 'class' => 'mt-2 w-full']) ?></noscript></form>
<?php if ($qr): ?><?= F::open('/station-admin/settings/wallet', ['wallet' => $key, 'remove' => '1'], ['class' => 'mt-2']) ?><?= U::btn('Remove', '', 'ghost', 'close', ['type' => 'submit', 'class' => 'btn-sm w-full text-rose-700', 'data-confirm' => 'Remove the ' . $name . ' QR? Customers will no longer see ' . $name . ' at checkout.']) ?></form><?php endif ?></article><?php endforeach ?></div>
<dialog id="qr-crop-dialog" aria-labelledby="qr-dialog-title">
<div class="mb-4 flex items-center justify-between gap-3"><h3 id="qr-dialog-title" class="section-title flex items-center gap-2.5"><span class="title-icon"><?= U::icon('qr', 'size-5') ?></span><span data-qr-title>Crop your <span data-qr-wallet>QR</span></span></h3><button type="button" data-qr-close class="btn btn-ghost size-10 px-0" aria-label="Close"><?= U::icon('close', 'size-5') ?></button></div>
<ol class="mb-4 grid grid-cols-3 gap-2 text-xs font-semibold" aria-label="Progress"><?php foreach (['crop' => 'Crop', 'upload' => 'Upload', 'done' => 'Done'] as $i => $label): ?><li data-qr-step="<?= $i ?>" class="qr-step"<?= $i === 'crop' ? ' aria-current="step"' : '' ?>><span class="qr-step-no"><?= ['crop' => 1, 'upload' => 2, 'done' => 3][$i] ?></span><?= $label ?></li><?php endforeach ?></ol>
<div data-qr-view="crop"><p data-qr-status class="mb-3 rounded-lg bg-foam px-3 py-2 text-sm" role="status" aria-live="polite"></p>
<div data-qr-stage class="relative mx-auto w-fit select-none overflow-hidden rounded-xl bg-ink"><img data-qr-source alt="Your uploaded image" class="block max-h-[50vh] max-w-full">
<div data-qr-box class="qr-crop-box absolute touch-none cursor-move"><span class="qr-corner left-0 top-0 border-l-4 border-t-4"></span><span class="qr-corner right-0 top-0 border-r-4 border-t-4"></span><span class="qr-corner bottom-0 left-0 border-b-4 border-l-4"></span><span data-qr-handle class="absolute bottom-1 right-1 size-7 cursor-nwse-resize rounded-full border-2 border-white bg-water shadow" title="Drag to resize"></span></div></div>
<label class="mt-4 flex items-center gap-3 text-muted"><?= U::icon('minus', 'size-4 shrink-0') ?><input type="range" data-qr-size min="10" max="100" value="80" class="w-full accent-water" aria-label="Crop size"><?= U::icon('plus', 'size-4 shrink-0') ?></label>
<div class="mt-5 grid grid-cols-2 gap-2"><?= U::btn('Cancel', '', 'secondary', '', ['data-qr-close' => true]) ?><?= U::btn('Save QR', '', 'primary', 'check', ['data-qr-apply' => true]) ?></div></div>
<div data-qr-view="upload" hidden class="py-2 text-center"><div class="relative mx-auto size-44 overflow-hidden rounded-xl bg-white p-2 shadow-sm ring-1 ring-line"><img data-qr-result alt="Your cropped QR" class="size-full object-contain"><span class="qr-scan-line"></span></div>
<p class="mt-5 font-semibold text-ink">Uploading your QR…</p><div class="mx-auto mt-3 h-2 max-w-xs overflow-hidden rounded-full bg-foam" role="progressbar" aria-label="Upload progress" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0" data-qr-progressbar><span data-qr-progress class="block h-full rounded-full bg-water transition-[width] duration-300"></span></div><p data-qr-percent class="mt-2 text-xs font-semibold text-muted">0%</p></div>
<div data-qr-view="done" hidden class="py-2 text-center"><span class="qr-done mx-auto flex size-20 items-center justify-center rounded-full bg-emerald-50 text-emerald-600 ring-8 ring-emerald-50"><?= U::icon('check', 'size-10') ?></span>
<p class="mt-5 text-lg font-bold text-ink"><span data-qr-wallet>QR</span> QR saved!</p><p class="mt-1 text-sm text-muted">Customers can now pay with <span data-qr-wallet>it</span> at checkout.</p><?= U::btn('Done', '', 'primary', 'check', ['class' => 'mt-6 w-full', 'data-qr-done' => true]) ?></div>
<div data-qr-view="error" hidden class="py-2 text-center"><span class="qr-done mx-auto flex size-20 items-center justify-center rounded-full bg-rose-50 text-rose-600 ring-8 ring-rose-50"><?= U::icon('alert', 'size-9') ?></span>
<p data-qr-error-title class="mt-5 text-lg font-bold text-ink">Not saved</p><p data-qr-error class="mt-1 text-sm text-muted"></p><div class="mt-6 grid grid-cols-2 gap-2"><?= U::btn('Close', '', 'secondary', '', ['data-qr-close' => true]) ?><?= U::btn('Try again', '', 'primary', 'refresh', ['data-qr-retry' => true]) ?></div></div>
</dialog></section></div>
