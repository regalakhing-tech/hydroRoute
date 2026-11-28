<?php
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
<?php /* Feature [GCash payment]: The station's GCash QR. Customers scan it at checkout; without it they can only pay cash. */
try {
    $gcashQr = Workspace::get()->load(static fn (Workspace $w): array => ['qr' => $w->gcashQr($w->stationId())])['qr'] ?? null;
} catch (RuntimeException) {
    $gcashQr = null; // preview mode has no live workspace
} ?>
<section class="panel space-y-4 p-4 md:p-5"><?= U::title('GCash payments', 'credit') ?>
<p class="muted text-sm">Upload your GCash QR code so customers can pay online at checkout. They send the reference number and a screenshot. Find each payment in your GCash app and verify it on the order before preparing. Without a QR, customers pay cash only.</p>
<?php if ($gcashQr !== null): ?><img src="<?= U::e($gcashQr) ?>" alt="Your GCash QR code" class="mx-auto w-full max-w-xs rounded-lg border border-line bg-white object-contain"><?php else: ?><p class="rounded-lg bg-foam p-3 text-sm">No GCash QR yet. Customers can only pay cash.</p><?php endif ?>
<?= F::open('/station-admin/settings/gcash', [], ['enctype' => 'multipart/form-data', 'class' => 'space-y-4']) ?><div class="min-w-0"><label class="label" for="qr_image"><?= $gcashQr !== null ? 'Replace QR code' : 'GCash QR code' ?></label><input type="file" id="qr_image" name="qr_image" accept="image/jpeg,image/png,image/webp" required class="field" aria-describedby="qr_image-hint" data-crop-qr="#qr-cropper"><p class="hint" id="qr_image-hint">JPG, PNG or WebP, up to 2 MB. A screenshot is fine: you crop it to the QR code next.</p></div>
<div id="qr-cropper" hidden class="space-y-2"><p data-qr-status class="text-sm text-muted" role="status" aria-live="polite"></p><div data-qr-stage class="relative mx-auto w-full max-w-xs select-none rounded-lg border border-line"><img data-qr-source alt="Uploaded GCash QR image" class="block w-full rounded-lg"><div data-qr-box class="absolute touch-none cursor-move border-2 border-water bg-water/10"><span data-qr-handle class="absolute -right-3 -bottom-3 size-6 cursor-nwse-resize rounded-full border-2 border-white bg-water" title="Drag to resize"></span></div></div></div>
<?= $save('Save GCash QR') ?></form>
<?php if ($gcashQr !== null): ?><?= F::button('/station-admin/settings/gcash', ['remove' => '1'], 'Stop taking GCash', 'secondary', '', 'Customers will only be able to pay cash. Continue?') ?><?php endif ?></section></div>
