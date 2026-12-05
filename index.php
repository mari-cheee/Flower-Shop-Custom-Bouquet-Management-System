<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/order_rules.php';
require_once __DIR__ . '/config/database.php';

$pendingOrder = $_SESSION['pending_order_selection'] ?? [];
unset($_SESSION['pending_order_selection']);
if (!is_array($pendingOrder)) {
    $pendingOrder = [];
}
$pendingBouquetQuantities = is_array($pendingOrder['bouquet_qty'] ?? null)
    ? $pendingOrder['bouquet_qty']
    : [];
$pendingFlowerQuantities = is_array($pendingOrder['flower_qty'] ?? null)
    ? $pendingOrder['flower_qty']
    : [];
$pendingFillerQuantities = is_array($pendingOrder['filler_qty'] ?? null)
    ? $pendingOrder['filler_qty']
    : [];
$pendingWrapperId = is_scalar($pendingOrder['wrapper_id'] ?? null)
    ? (string) $pendingOrder['wrapper_id']
    : '';
$pendingRibbonId = is_scalar($pendingOrder['ribbon_id'] ?? null)
    ? (string) $pendingOrder['ribbon_id']
    : '';
$customWasEnabled = ($pendingOrder['custom_enabled'] ?? '') === '1';
$currentCustomer = current_user();
$customerNameValue = $currentCustomer !== null && ($currentCustomer['role'] ?? '') === 'customer'
    ? (string) ($currentCustomer['full_name'] ?? '')
    : '';

$bookingDateBounds = booking_date_bounds($pdo);

$materialStatement = $pdo->query(
    "SELECT id, name, category, unit, stock_qty, default_unit_price
     FROM raw_materials
     WHERE is_active = 1 AND stock_qty > 0
       AND category IN ('flower', 'filler', 'wrapper', 'ribbon')
     ORDER BY category, name"
);
$materialsByCategory = [
    'flower' => [],
    'filler' => [],
    'wrapper' => [],
    'ribbon' => [],
];

foreach ($materialStatement->fetchAll() as $material) {
    $materialsByCategory[$material['category']][] = $material;
}

$bouquetStatement = $pdo->query(
    'SELECT b.id, b.name, b.description, b.selling_price
     FROM bouquets AS b
     WHERE b.is_active = 1
       AND EXISTS (
           SELECT 1
           FROM bouquet_ingredients AS bi
           WHERE bi.bouquet_id = b.id
       )
       AND NOT EXISTS (
           SELECT 1
           FROM bouquet_ingredients AS bi
           JOIN raw_materials AS rm ON rm.id = bi.raw_material_id
           WHERE bi.bouquet_id = b.id
             AND (rm.is_active = 0 OR bi.quantity_per_bouquet <= 0
                  OR rm.stock_qty < bi.quantity_per_bouquet)
       )
     ORDER BY b.name'
);
$bouquets = $bouquetStatement->fetchAll();
$bouquetFallbackImages = [
    1 => 'https://images.unsplash.com/photo-1518895949257-7621c3c786d7?auto=format&fit=crop&w=1000&q=85',
    2 => 'https://images.unsplash.com/photo-1490750967868-88aa4486c946?auto=format&fit=crop&w=1000&q=85',
];
$defaultBouquetImage = 'https://images.unsplash.com/photo-1525310072745-f49212b5ac6d?auto=format&fit=crop&w=1000&q=85';
$heroImage = 'https://images.unsplash.com/photo-1520763185298-1b434c919102?auto=format&fit=crop&w=1500&q=90';

$recipeStatement = $pdo->query(
    'SELECT bi.bouquet_id, bi.raw_material_id, bi.quantity_per_bouquet, rm.stock_qty
     FROM bouquet_ingredients AS bi
     JOIN raw_materials AS rm ON rm.id = bi.raw_material_id
     WHERE rm.is_active = 1 AND bi.quantity_per_bouquet > 0'
);
$bouquetMaxQuantities = [];
foreach ($recipeStatement->fetchAll() as $ingredient) {
    $bouquetId = (int) $ingredient['bouquet_id'];
    $ingredientMax = (int) floor(
        (float) $ingredient['stock_qty'] / (float) $ingredient['quantity_per_bouquet']
    );
    if (!isset($bouquetMaxQuantities[$bouquetId]) || $ingredientMax < $bouquetMaxQuantities[$bouquetId]) {
        $bouquetMaxQuantities[$bouquetId] = $ingredientMax;
    }
}

$pageTitle = 'Build Your Bouquet';
require __DIR__ . '/includes/header.php';
?>
<section class="hero-section mb-5">
    <div class="hero-copy">
        <p class="eyebrow"><span aria-hidden="true">✿</span> A little joy, wrapped in blooms</p>
        <h1>Make their day<br><em>blush with joy.</em></h1>
        <p class="hero-description">
            Handpicked flowers, thoughtful details, and a bouquet made just for the moment.
        </p>
        <div class="hero-actions">
            <a class="btn btn-flower btn-lg" href="#collections">Explore bouquets <span aria-hidden="true">→</span></a>
            <a class="hero-text-link" href="#custom-section">Create something personal</a>
        </div>
        <div class="hero-note">
            <span class="hero-note-icon" aria-hidden="true">♡</span>
            <span>Made with care, from the first stem to the final ribbon.</span>
        </div>
    </div>
    <div class="hero-visual">
        <img src="<?= h($heroImage) ?>" alt="A soft, romantic arrangement of fresh flowers" fetchpriority="high">
        <div class="hero-image-caption">
            <span class="caption-flower" aria-hidden="true">✿</span>
            <span><small>A thoughtful way to say</small><strong>“I'm thinking of you”</strong></span>
        </div>
        <span class="hero-sparkle sparkle-one" aria-hidden="true">✧</span>
        <span class="hero-sparkle sparkle-two" aria-hidden="true">✿</span>
    </div>
</section>

<section class="promise-strip mb-5" aria-label="Our promise">
    <div class="promise-item">
        <span class="promise-icon" aria-hidden="true">✿</span>
        <span><strong>Freshly selected</strong><small>Based on today's stock</small></span>
    </div>
    <div class="promise-item">
        <span class="promise-icon" aria-hidden="true">♡</span>
        <span><strong>Made personal</strong><small>Custom stems and finishing touches</small></span>
    </div>
    <div class="promise-item">
        <span class="promise-icon" aria-hidden="true">⌖</span>
        <span><strong>Easy to follow</strong><small>Track your order with a reference</small></span>
    </div>
</section>

<form action="<?= h(app_url('checkout.php')) ?>" method="post" enctype="multipart/form-data" id="orderForm">
    <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">

    <section class="collection-section mb-5" id="collections" aria-labelledby="readyMadeHeading">
        <div class="section-heading">
            <div>
                <p class="eyebrow mb-2">Find your feeling</p>
                <h2 id="readyMadeHeading">Bouquets to make them smile</h2>
                <p class="section-description">Thoughtfully arranged favorites, ready to make someone’s day.</p>
            </div>
            <span class="section-flower" aria-hidden="true">✿</span>
        </div>
        <?php if ($bouquets === []): ?>
            <div class="empty-state">
                <span aria-hidden="true">♡</span>
                <p>No ready-made bouquets are available just now. Create a custom arrangement instead.</p>
                <a class="btn btn-outline-flower" href="#custom-section">Build a custom bouquet</a>
            </div>
        <?php else: ?>
            <div class="row g-4">
                <?php foreach ($bouquets as $bouquet): ?>
                    <?php $maxBouquetQuantity = $bouquetMaxQuantities[(int) $bouquet['id']] ?? 0; ?>
                    <?php if ($maxBouquetQuantity < 1) { continue; } ?>
                    <?php $bouquetImage = $bouquetFallbackImages[(int) $bouquet['id']] ?? $defaultBouquetImage; ?>
                    <?php $selectedBouquetQuantity = (int) ($pendingBouquetQuantities[$bouquet['id']] ?? 0); ?>
                    <?php if ($selectedBouquetQuantity < 0 || $selectedBouquetQuantity > $maxBouquetQuantity) { $selectedBouquetQuantity = 0; } ?>
                    <div class="col-sm-6 col-xl-4">
                        <article class="bouquet-card h-100">
                            <div class="bouquet-image-wrap">
                                <img src="<?= h($bouquetImage) ?>" alt="<?= h($bouquet['name']) ?>"
                                     loading="lazy" decoding="async">
                                <span class="bouquet-image-label">Thoughtfully arranged</span>
                            </div>
                            <div class="bouquet-card-body">
                                <div class="d-flex justify-content-between align-items-start gap-3">
                                    <div>
                                        <h3><?= h($bouquet['name']) ?></h3>
                                        <p class="bouquet-description"><?= h((string) ($bouquet['description'] ?? '')) ?></p>
                                    </div>
                                    <span class="bouquet-price">₱<?= h(number_format((float) $bouquet['selling_price'], 2)) ?></span>
                                </div>
                                <div class="bouquet-order-row">
                                    <div class="quantity-wrap">
                                        <label for="bouquet-<?= (int) $bouquet['id'] ?>">Quantity</label>
                                        <div class="quantity-control">
                                            <input class="form-control bouquet-quantity" type="number" min="0"
                                                   max="<?= $maxBouquetQuantity ?>" step="1"
                                                   value="<?= $selectedBouquetQuantity ?>"
                                                   id="bouquet-<?= (int) $bouquet['id'] ?>"
                                                   name="bouquet_qty[<?= (int) $bouquet['id'] ?>]"
                                                   data-price="<?= h((string) $bouquet['selling_price']) ?>">
                                            <span>of <?= $maxBouquetQuantity ?></span>
                                        </div>
                                    </div>
                                    <button class="btn btn-bouquet-add" type="button"
                                            data-quantity-input="bouquet-<?= (int) $bouquet['id'] ?>">
                                        Add <span aria-hidden="true">+</span>
                                    </button>
                                </div>
                            </div>
                        </article>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>

    <section class="custom-section mb-5" id="custom-section" aria-labelledby="customHeading">
        <div class="section-heading custom-section-heading">
            <div>
                <p class="eyebrow mb-2">Made for them</p>
                <h2 id="customHeading">Create your own bouquet</h2>
                <p class="section-description">Choose the blooms, colors, and finishing touches that feel just right.</p>
            </div>
            <div class="custom-toggle">
                <input class="form-check-input" type="checkbox" role="switch" name="custom_enabled"
                       id="custom-enabled" value="1" <?= $customWasEnabled ? 'checked' : '' ?>>
                <label for="custom-enabled">Add a custom design</label>
            </div>
        </div>
        <div class="builder-panel">
            <div class="builder-intro">
                <span class="builder-step">YOUR DESIGN</span>
                <h3>Start with a bloom</h3>
                <p>Select at least one main flower, then finish it with a wrapper and ribbon.</p>
                <p class="stem-counter" id="custom-stem-count" aria-live="polite">
                    <span aria-hidden="true">✿</span> 0 stems selected
                </p>
            </div>
            <div id="custom-builder" class="row g-4" <?= $customWasEnabled ? '' : 'hidden' ?>>
                <div class="col-lg-5">
                    <h4 class="builder-column-title">01 <span>Main flowers</span></h4>
                    <?php if ($materialsByCategory['flower'] === []): ?>
                        <p class="text-secondary">No main flowers are in stock.</p>
                    <?php endif; ?>
                    <?php foreach ($materialsByCategory['flower'] as $material): ?>
                        <?php $selectedFlowerQuantity = (int) ($pendingFlowerQuantities[$material['id']] ?? 0); ?>
                        <?php $maxFlowerQuantity = (int) floor((float) $material['stock_qty']); ?>
                        <?php if ($selectedFlowerQuantity < 0 || $selectedFlowerQuantity > $maxFlowerQuantity) { $selectedFlowerQuantity = 0; } ?>
                        <div class="row g-2 align-items-center mb-2">
                            <label class="col form-label mb-0" for="flower-<?= (int) $material['id'] ?>">
                                <?= h($material['name']) ?> <small class="text-secondary">(₱<?= h(number_format((float) $material['default_unit_price'], 2)) ?>/<?= h($material['unit']) ?>)</small>
                            </label>
                            <div class="col-auto">
                                <input class="form-control custom-quantity flower-quantity" type="number" min="0"
                                       max="<?= $maxFlowerQuantity ?>" value="<?= $selectedFlowerQuantity ?>" step="1"
                                       id="flower-<?= (int) $material['id'] ?>"
                                       name="flower_qty[<?= (int) $material['id'] ?>]"
                                       data-price="<?= h((string) $material['default_unit_price']) ?>"
                                       <?= $customWasEnabled ? '' : 'disabled' ?>>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
                <div class="col-lg-4">
                    <h4 class="builder-column-title">02 <span>Fillers</span></h4>
                    <?php if ($materialsByCategory['filler'] === []): ?>
                        <p class="text-secondary">No fillers are in stock.</p>
                    <?php endif; ?>
                    <?php foreach ($materialsByCategory['filler'] as $material): ?>
                        <?php $selectedFillerQuantity = (int) ($pendingFillerQuantities[$material['id']] ?? 0); ?>
                        <?php $maxFillerQuantity = (int) floor((float) $material['stock_qty']); ?>
                        <?php if ($selectedFillerQuantity < 0 || $selectedFillerQuantity > $maxFillerQuantity) { $selectedFillerQuantity = 0; } ?>
                        <div class="row g-2 align-items-center mb-2">
                            <label class="col form-label mb-0" for="filler-<?= (int) $material['id'] ?>">
                                <?= h($material['name']) ?> <small class="text-secondary">(₱<?= h(number_format((float) $material['default_unit_price'], 2)) ?>/<?= h($material['unit']) ?>)</small>
                            </label>
                            <div class="col-auto">
                                <input class="form-control custom-quantity filler-quantity" type="number" min="0"
                                       max="<?= $maxFillerQuantity ?>" value="<?= $selectedFillerQuantity ?>" step="1"
                                       id="filler-<?= (int) $material['id'] ?>"
                                       name="filler_qty[<?= (int) $material['id'] ?>]"
                                       data-price="<?= h((string) $material['default_unit_price']) ?>"
                                       <?= $customWasEnabled ? '' : 'disabled' ?>>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
                <div class="col-lg-3">
                    <h4 class="builder-column-title">03 <span>Finishing touches</span></h4>
                    <label class="form-label" for="wrapper-id">Wrapper</label>
                    <select class="form-select custom-selection mb-3" name="wrapper_id" id="wrapper-id"
                            <?= $customWasEnabled ? '' : 'disabled' ?>>
                        <option value="">Choose wrapper</option>
                        <?php foreach ($materialsByCategory['wrapper'] as $material): ?>
                            <option value="<?= (int) $material['id'] ?>"
                                    data-price="<?= h((string) $material['default_unit_price']) ?>"
                                    <?= $pendingWrapperId === (string) $material['id'] ? 'selected' : '' ?>>
                                <?= h($material['name']) ?> — ₱<?= h(number_format((float) $material['default_unit_price'], 2)) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <label class="form-label" for="ribbon-id">Ribbon</label>
                    <select class="form-select custom-selection" name="ribbon_id" id="ribbon-id"
                            <?= $customWasEnabled ? '' : 'disabled' ?>>
                        <option value="">Choose ribbon</option>
                        <?php foreach ($materialsByCategory['ribbon'] as $material): ?>
                            <option value="<?= (int) $material['id'] ?>"
                                    data-price="<?= h((string) $material['default_unit_price']) ?>"
                                    <?= $pendingRibbonId === (string) $material['id'] ? 'selected' : '' ?>>
                                <?= h($material['name']) ?> — ₱<?= h(number_format((float) $material['default_unit_price'], 2)) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
        </div>
    </section>

    <section class="details-section mb-5" id="order-details" aria-labelledby="scheduleHeading">
        <div class="section-heading">
            <div>
                <p class="eyebrow mb-2">Almost there</p>
                <h2 id="scheduleHeading">Make it a moment to remember</h2>
                <p class="section-description">Tell us who it’s for and when it should arrive.</p>
            </div>
            <span class="section-flower" aria-hidden="true">♡</span>
        </div>
        <div class="details-card">
            <div class="row g-3">
                <div class="col-md-6">
                    <label class="form-label" for="customer-name">Your name</label>
                    <input class="form-control" id="customer-name" name="customer_name" maxlength="120"
                           autocomplete="name" required value="<?= h($customerNameValue) ?>">
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="customer-contact">Contact number</label>
                    <input class="form-control" id="customer-contact" name="customer_contact" maxlength="40"
                           autocomplete="tel" required>
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="recipient-name">Recipient name</label>
                    <input class="form-control" id="recipient-name" name="recipient_name" maxlength="120" required>
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="fulfillment-method">Fulfillment</label>
                    <select class="form-select" id="fulfillment-method" name="fulfillment_method" required>
                        <option value="delivery">Delivery</option>
                        <option value="pickup" selected>Pickup</option>
                    </select>
                </div>
                <div class="col-12" id="address-field" hidden>
                    <label class="form-label" for="delivery-address">Delivery address</label>
                    <textarea class="form-control" id="delivery-address" name="delivery_address" rows="2"
                              maxlength="500" disabled></textarea>
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="delivery-date">Preferred date</label>
                    <input class="form-control" id="delivery-date" name="delivery_date" type="date"
                           min="<?= h($bookingDateBounds['first']) ?>" max="<?= h($bookingDateBounds['last']) ?>" required>
                    <small class="form-text">Book up to 30 days ahead. Each time slot has limited capacity.</small>
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="time-slot">Preferred time</label>
                    <select class="form-select" id="time-slot" name="time_slot"
                            data-availability-url="<?= h(app_url('slot_availability.php')) ?>" required>
                        <option value="">Choose a time slot</option>
                        <option value="morning">Morning</option>
                        <option value="afternoon">Afternoon</option>
                        <option value="evening">Evening</option>
                    </select>
                    <div class="form-text" id="slot-availability-message" aria-live="polite">
                        Select a date to check available time slots.
                    </div>
                </div>
                <div class="col-12">
                    <label class="form-label" for="gift-message">Gift card message</label>
                    <textarea class="form-control" id="gift-message" name="gift_message" rows="3"
                              maxlength="1000"></textarea>
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="payment-method">Payment method</label>
                    <select class="form-select" id="payment-method" name="payment_method" required>
                        <option value="cash_on_pickup">Cash on Pickup</option>
                        <option value="gcash">GCash</option>
                        <option value="maya">Maya</option>
                    </select>
                </div>
                <div class="col-md-6" id="proof-field" hidden>
                    <label class="form-label" for="payment-proof">Payment screenshot (JPG or PNG, up to 5 MB)</label>
                    <input class="form-control" id="payment-proof" name="payment_proof" type="file"
                           accept=".jpg,.jpeg,.png,image/jpeg,image/png" disabled>
                </div>
            </div>
        </div>
    </section>

    <div class="order-summary-bar sticky-bottom mb-4">
        <div class="card-body d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-3">
            <div>
                <span class="text-secondary">Estimated total</span>
                <strong class="fs-4 ms-2" id="order-total">₱0.00</strong>
                <div class="small text-secondary">Final total is recalculated from database prices at checkout.</div>
            </div>
            <button type="submit" class="btn btn-flower btn-lg">Continue to checkout</button>
        </div>
    </div>
</form>

<script>
(() => {
    const form = document.getElementById('orderForm');
    const customToggle = document.getElementById('custom-enabled');
    const customBuilder = document.getElementById('custom-builder');
    const paymentMethod = document.getElementById('payment-method');
    const proofField = document.getElementById('proof-field');
    const proofInput = document.getElementById('payment-proof');
    const fulfillment = document.getElementById('fulfillment-method');
    const addressField = document.getElementById('address-field');
    const addressInput = document.getElementById('delivery-address');
    const totalDisplay = document.getElementById('order-total');
    const stemCountDisplay = document.getElementById('custom-stem-count');
    const dateInput = document.getElementById('delivery-date');
    const timeSlot = document.getElementById('time-slot');
    const slotMessage = document.getElementById('slot-availability-message');
    let availabilityRequest = 0;
    const slotLabels = { morning: 'Morning', afternoon: 'Afternoon', evening: 'Evening' };

    const updateTotal = () => {
        let total = 0;
        let stemCount = 0;
        form.querySelectorAll('.bouquet-quantity').forEach((input) => {
            total += Number(input.dataset.price || 0) * Number(input.value || 0);
        });
        if (customToggle.checked) {
            form.querySelectorAll('.custom-quantity').forEach((input) => {
                total += Number(input.dataset.price || 0) * Number(input.value || 0);
                stemCount += Number(input.value || 0);
            });
            ['wrapper-id', 'ribbon-id'].forEach((id) => {
                const select = document.getElementById(id);
                const price = select.selectedOptions[0]?.dataset.price;
                if (select.value && price) total += Number(price);
            });
        }
        totalDisplay.textContent = new Intl.NumberFormat('en-PH', {
            style: 'currency',
            currency: 'PHP'
        }).format(total);
        stemCountDisplay.textContent = `${stemCount} ${stemCount === 1 ? 'stem' : 'stems'} selected`;
    };

    customToggle.addEventListener('change', () => {
        customBuilder.hidden = !customToggle.checked;
        customBuilder.querySelectorAll('input, select').forEach((input) => {
            input.disabled = !customToggle.checked;
        });
        updateTotal();
    });
    form.querySelectorAll('input[type="number"], select').forEach((input) => {
        input.addEventListener('input', updateTotal);
        input.addEventListener('change', updateTotal);
    });
    form.querySelectorAll('.btn-bouquet-add').forEach((button) => {
        button.addEventListener('click', () => {
            const input = document.getElementById(button.dataset.quantityInput);
            if (!input) return;
            const currentQuantity = Number(input.value || 0);
            const maxQuantity = Number(input.max);
            input.value = String(Math.min(maxQuantity, Math.max(1, currentQuantity + 1)));
            input.dispatchEvent(new Event('input', { bubbles: true }));
        });
    });
    paymentMethod.addEventListener('change', () => {
        const needsProof = paymentMethod.value === 'gcash' || paymentMethod.value === 'maya';
        proofField.hidden = !needsProof;
        proofInput.disabled = !needsProof;
        proofInput.required = needsProof;
    });
    fulfillment.addEventListener('change', () => {
        const needsAddress = fulfillment.value === 'delivery';
        addressField.hidden = !needsAddress;
        addressInput.required = needsAddress;
        addressInput.disabled = !needsAddress;
    });
    const checkSlotAvailability = async () => {
        const requestNumber = ++availabilityRequest;
        const selectedDate = dateInput.value;
        Object.entries(slotLabels).forEach(([slot, label]) => {
            const option = Array.from(timeSlot.options).find((item) => item.value === slot);
            option.disabled = false;
            option.textContent = label;
        });
        if (!selectedDate) {
            slotMessage.textContent = 'Select a date to check available time slots.';
            return;
        }

        slotMessage.textContent = 'Checking time-slot availability...';
        try {
            const response = await fetch(
                `${timeSlot.dataset.availabilityUrl}?date=${encodeURIComponent(selectedDate)}`,
                { headers: { Accept: 'application/json' }, cache: 'no-store' }
            );
            const result = await response.json();
            if (requestNumber !== availabilityRequest) return;
            if (!response.ok || !result.slots) {
                throw new Error(result.error || 'Availability check failed.');
            }

            Object.entries(slotLabels).forEach(([slot, label]) => {
                const option = Array.from(timeSlot.options).find((item) => item.value === slot);
                const availability = result.slots[slot];
                option.disabled = !availability.available;
                option.textContent = availability.available
                    ? `${label} — ${availability.remaining} spots left`
                    : `${label} — full`;
                if (option.disabled && option.selected) timeSlot.value = '';
            });
            slotMessage.textContent = 'Availability is checked again when you submit your order.';
        } catch (error) {
            if (requestNumber !== availabilityRequest) return;
            slotMessage.textContent = 'Could not check live availability. The shop will recheck your slot at checkout.';
        }
    };
    dateInput.addEventListener('change', checkSlotAvailability);
    fulfillment.dispatchEvent(new Event('change'));
    paymentMethod.dispatchEvent(new Event('change'));
    updateTotal();
})();
</script>
<?php require __DIR__ . '/includes/footer.php'; ?>
