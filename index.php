<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/order_rules.php';
require_once __DIR__ . '/config/database.php';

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
<section class="p-4 p-md-5 mb-4 rounded-3" style="background: #f7eef0;">
    <div class="col-lg-8 px-0">
        <p class="text-uppercase small fw-semibold text-secondary mb-2">Made with care</p>
        <h1 class="display-6 fw-bold">Flowers for every thoughtful moment</h1>
        <p class="lead mb-0">Choose a ready-made arrangement or create a custom bouquet from today's available stock.</p>
    </div>
</section>

<form action="<?= h(app_url('checkout.php')) ?>" method="post" enctype="multipart/form-data" id="orderForm">
    <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">

    <section class="mb-5" aria-labelledby="readyMadeHeading">
        <div class="d-flex justify-content-between align-items-end mb-3">
            <div>
                <h2 class="h3 mb-1" id="readyMadeHeading">Ready-made bouquets</h2>
                <p class="text-secondary mb-0">Prices and availability are checked again at checkout.</p>
            </div>
        </div>
        <?php if ($bouquets === []): ?>
            <div class="alert alert-info">No ready-made bouquets are currently available.</div>
        <?php else: ?>
            <div class="row g-3">
                <?php foreach ($bouquets as $bouquet): ?>
                    <?php $maxBouquetQuantity = $bouquetMaxQuantities[(int) $bouquet['id']] ?? 0; ?>
                    <?php if ($maxBouquetQuantity < 1) { continue; } ?>
                    <div class="col-md-6 col-lg-4">
                        <article class="card h-100 shadow-sm">
                            <div class="card-body d-flex flex-column">
                                <h3 class="h5"><?= h($bouquet['name']) ?></h3>
                                <p class="text-secondary flex-grow-1"><?= h((string) ($bouquet['description'] ?? '')) ?></p>
                                <p class="fs-5 fw-semibold mb-3 bouquet-price"
                                   data-price="<?= h((string) $bouquet['selling_price']) ?>">
                                    ₱<?= h(number_format((float) $bouquet['selling_price'], 2)) ?>
                                </p>
                                <label class="form-label" for="bouquet-<?= (int) $bouquet['id'] ?>">Quantity</label>
                                <input class="form-control bouquet-quantity" type="number" min="0"
                                       max="<?= $maxBouquetQuantity ?>" step="1" value="0"
                                       id="bouquet-<?= (int) $bouquet['id'] ?>"
                                       name="bouquet_qty[<?= (int) $bouquet['id'] ?>]"
                                       data-price="<?= h((string) $bouquet['selling_price']) ?>">
                                <small class="form-text">Available: <?= $maxBouquetQuantity ?></small>
                            </div>
                        </article>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>

    <section class="card shadow-sm mb-5" aria-labelledby="customHeading">
        <div class="card-body p-4">
            <div class="form-check form-switch mb-3">
                <input class="form-check-input" type="checkbox" role="switch" name="custom_enabled"
                       id="custom-enabled" value="1">
                <label class="form-check-label fw-semibold" for="custom-enabled">
                    <span class="h3 d-block mb-1" id="customHeading">Build a custom bouquet</span>
                    Add a custom bouquet to this order.
                </label>
            </div>
            <p class="text-secondary">Select stems, one wrapper, and one ribbon. The displayed price uses current material prices.</p>
            <p class="small fw-semibold" id="custom-stem-count" aria-live="polite">0 stems selected</p>
            <div id="custom-builder" class="row g-4" hidden>
                <div class="col-lg-5">
                    <h3 class="h5">Main flowers</h3>
                    <?php if ($materialsByCategory['flower'] === []): ?>
                        <p class="text-secondary">No main flowers are in stock.</p>
                    <?php endif; ?>
                    <?php foreach ($materialsByCategory['flower'] as $material): ?>
                        <div class="row g-2 align-items-center mb-2">
                            <label class="col form-label mb-0" for="flower-<?= (int) $material['id'] ?>">
                                <?= h($material['name']) ?> <small class="text-secondary">(₱<?= h(number_format((float) $material['default_unit_price'], 2)) ?>/<?= h($material['unit']) ?>)</small>
                            </label>
                            <div class="col-auto">
                                <input class="form-control custom-quantity flower-quantity" type="number" min="0"
                                       max="<?= (int) floor((float) $material['stock_qty']) ?>" value="0" step="1"
                                       id="flower-<?= (int) $material['id'] ?>"
                                       name="flower_qty[<?= (int) $material['id'] ?>]"
                                       data-price="<?= h((string) $material['default_unit_price']) ?>" disabled>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
                <div class="col-lg-4">
                    <h3 class="h5">Fillers</h3>
                    <?php if ($materialsByCategory['filler'] === []): ?>
                        <p class="text-secondary">No fillers are in stock.</p>
                    <?php endif; ?>
                    <?php foreach ($materialsByCategory['filler'] as $material): ?>
                        <div class="row g-2 align-items-center mb-2">
                            <label class="col form-label mb-0" for="filler-<?= (int) $material['id'] ?>">
                                <?= h($material['name']) ?> <small class="text-secondary">(₱<?= h(number_format((float) $material['default_unit_price'], 2)) ?>/<?= h($material['unit']) ?>)</small>
                            </label>
                            <div class="col-auto">
                                <input class="form-control custom-quantity filler-quantity" type="number" min="0"
                                       max="<?= (int) floor((float) $material['stock_qty']) ?>" value="0" step="1"
                                       id="filler-<?= (int) $material['id'] ?>"
                                       name="filler_qty[<?= (int) $material['id'] ?>]"
                                       data-price="<?= h((string) $material['default_unit_price']) ?>" disabled>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
                <div class="col-lg-3">
                    <h3 class="h5">Finishing touches</h3>
                    <label class="form-label" for="wrapper-id">Wrapper</label>
                    <select class="form-select custom-selection mb-3" name="wrapper_id" id="wrapper-id" disabled>
                        <option value="">Choose wrapper</option>
                        <?php foreach ($materialsByCategory['wrapper'] as $material): ?>
                            <option value="<?= (int) $material['id'] ?>"
                                    data-price="<?= h((string) $material['default_unit_price']) ?>">
                                <?= h($material['name']) ?> — ₱<?= h(number_format((float) $material['default_unit_price'], 2)) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <label class="form-label" for="ribbon-id">Ribbon</label>
                    <select class="form-select custom-selection" name="ribbon_id" id="ribbon-id" disabled>
                        <option value="">Choose ribbon</option>
                        <?php foreach ($materialsByCategory['ribbon'] as $material): ?>
                            <option value="<?= (int) $material['id'] ?>"
                                    data-price="<?= h((string) $material['default_unit_price']) ?>">
                                <?= h($material['name']) ?> — ₱<?= h(number_format((float) $material['default_unit_price'], 2)) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
        </div>
    </section>

    <section class="card shadow-sm mb-5" aria-labelledby="scheduleHeading">
        <div class="card-body p-4">
            <h2 class="h3 mb-4" id="scheduleHeading">Your details &amp; schedule</h2>
            <div class="row g-3">
                <div class="col-md-6">
                    <label class="form-label" for="customer-name">Your name</label>
                    <input class="form-control" id="customer-name" name="customer_name" maxlength="120" required>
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

    <div class="card shadow-sm sticky-bottom mb-4">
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
