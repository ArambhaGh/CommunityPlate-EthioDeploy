<?php
require_once '../config/database.php';
require_once '../config/session.php';
require_once '../config/helpers.php';
require_once '../config/validation.php';
require_once '../config/audit.php';
require_once '../src/Services/DonationWorkflow.php';

requireDonorLogin();

$conn = getDbConnection();
$categories = $conn->query("SELECT id, name FROM food_categories WHERE is_active = 1 ORDER BY id")->fetchAll();
$categoryIds = array_map('intval', array_column($categories, 'id'));

$error = '';
$success = '';

// Re-show what the donor typed if validation fails.
function old($key, $default = '')
{
    return htmlspecialchars(is_string($_POST[$key] ?? null) ? $_POST[$key] : $default, ENT_QUOTES, 'UTF-8');
}
function selected($key, $value, $default = '')
{
    $current = is_string($_POST[$key] ?? null) ? $_POST[$key] : $default;
    return $current === (string)$value ? ' selected' : '';
}
function checked($key)
{
    return isset($_POST[$key]) ? ' checked' : '';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_require();

    $description = post_string('description');
    $pickupInstructions = post_string('pickup_instructions');
    $categoryId = (int)post_string('food_category_id');
    $quantityRaw = post_string('quantity_value');
    $quantityUnit = post_string('quantity_unit');
    $dietType = post_string('diet_type');
    $storage = post_string('storage_condition');
    $pickupStartTime = parse_datetime_input($_POST['pickup_start_time'] ?? '');
    $pickupEndTime = parse_datetime_input($_POST['pickup_end_time'] ?? '');
    $preparedRaw = post_string('prepared_at');
    $expiresRaw = post_string('expires_at');
    $preparedAt = $preparedRaw === '' ? null : parse_datetime_input($preparedRaw);
    $expiresAt = $expiresRaw === '' ? null : parse_datetime_input($expiresRaw);

    $isKosher = isset($_POST['is_kosher']) ? 1 : 0;
    $isGlutenFree = isset($_POST['is_gluten_free']) ? 1 : 0;
    $containsNuts = isset($_POST['contains_nuts']) ? 1 : 0;
    $containsDairy = isset($_POST['contains_dairy']) ? 1 : 0;

    $isRecurring = isset($_POST['is_recurring']) ? 1 : 0;
    $recurrencePattern = $isRecurring ? post_string('recurrence_pattern') : null;

    $quantityValue = is_numeric($quantityRaw) ? round((float)$quantityRaw, 2) : null;
    $donorId = getDonorId();

    if ($description === '' || $pickupStartTime === null || $pickupEndTime === null) {
        $error = 'Please fill in all required fields with valid dates.';
    } elseif (strlen($description) > 1000 || strlen($pickupInstructions) > 500) {
        $error = 'The description or pickup instructions are too long.';
    } elseif (!in_array($categoryId, $categoryIds, true)) {
        $error = 'Please choose a food category.';
    } elseif ($quantityValue === null || $quantityValue <= 0 || $quantityValue > 100000) {
        $error = 'Please enter a quantity greater than zero.';
    } elseif (!isset(FOOD_UNITS[$quantityUnit])) {
        $error = 'Please choose a unit for the quantity.';
    } elseif (in_array($quantityUnit, ['meals', 'items'], true) && floor($quantityValue) != $quantityValue) {
        $error = 'Meals and items must be whole numbers.';
    } elseif (!isset(DIET_TYPES[$dietType])) {
        $error = 'Please choose the diet type of the food.';
    } elseif ($storage !== '' && !isset(STORAGE_CONDITIONS[$storage])) {
        $error = 'Please choose a valid storage condition.';
    } elseif (($preparedRaw !== '' && $preparedAt === null) || ($expiresRaw !== '' && $expiresAt === null)) {
        $error = 'The prepared-at or food-safe-until time is not a valid date.';
    } elseif (strtotime($pickupEndTime) <= strtotime($pickupStartTime)) {
        $error = 'Pickup end time must be after start time.';
    } elseif (strtotime($pickupEndTime) <= time()) {
        $error = 'The pickup window has already ended.';
    } elseif ($preparedAt !== null && strtotime($preparedAt) > time() + 3600) {
        $error = 'Prepared-at time cannot be in the future.';
    } elseif ($expiresAt !== null && $preparedAt !== null && strtotime($expiresAt) <= strtotime($preparedAt)) {
        $error = 'Food-safe-until must be after the time it was prepared.';
    } elseif ($expiresAt !== null && strtotime($expiresAt) <= time()) {
        $error = 'The food-safe-until time has already passed.';
    } elseif ($expiresAt !== null && strtotime($expiresAt) <= strtotime($pickupStartTime)) {
        $error = 'The food would expire before the pickup window starts. Move the pickup earlier or check the safe-until time.';
    } elseif ($isRecurring && !in_array($recurrencePattern, ['daily', 'weekly', 'biweekly', 'monthly'], true)) {
        $error = 'Please choose a valid recurrence pattern.';
    } else {
        $flags = dietFlagsFromType($dietType);
        // Old free-text column is still filled so existing screens keep working.
        $legacyQuantity = rtrim(rtrim(number_format($quantityValue, 2, '.', ''), '0'), '.') . ' ' . $quantityUnit;

        $sql = "INSERT INTO donations (donor_id, description, pickup_instructions, pickup_start_time,
                pickup_end_time, quantity, is_vegetarian, is_vegan, is_Non_Veg, is_kosher,
                is_gluten_free, contains_nuts, contains_dairy, is_recurring, recurrence_pattern,
                food_category_id, quantity_value, quantity_unit, diet_type, storage_condition,
                prepared_at, expires_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";

        $stmt = $conn->prepare($sql);
        $stmt->execute([$donorId, $description, $pickupInstructions, $pickupStartTime, $pickupEndTime, $legacyQuantity,
                        $flags['is_vegetarian'], $flags['is_vegan'], $flags['is_Non_Veg'], $isKosher,
                        $isGlutenFree, $containsNuts, $containsDairy, $isRecurring, $recurrencePattern,
                        $categoryId, $quantityValue, $quantityUnit, $dietType, $storage === '' ? null : $storage,
                        $preparedAt, $expiresAt]);
        $newDonationId = (int)$conn->lastInsertId();
        DonationWorkflow::recordCreated($conn, $newDonationId, 'donor', $donorId);
        audit_log('donation.create', 'donation', $newDonationId);
        $success = 'Donation submitted successfully! It will be visible once approved by an admin.';
        $_POST = []; // clear the form after success
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>New Donation - Community Plate</title>
    <link rel="stylesheet" href="../css/style.css">
</head>
<body>
    <header>
        <div class="container">
            <h1>🍽️ Community Plate</h1>
            <nav>
                <ul>
                    <li><a href="dashboard.php">Dashboard</a></li>
                    <li><a href="new_donation.php">New Donation</a></li>
                    <li><a href="profile.php">Profile</a></li>
                    <li><a href="../leaderboard.php">Leaderboard</a></li>
                    <li><a href="logout.php">Logout</a></li>
                </ul>
            </nav>
        </div>
    </header>

    <div class="form-container" style="max-width: 700px;">
        <h2>List a New Food Donation</h2>
        
        <?php if ($error): ?>
            <div class="alert alert-error"><?php echo $error; ?></div>
        <?php endif; ?>
        
        <?php if ($success): ?>
            <div class="alert alert-success"><?php echo $success; ?></div>
        <?php endif; ?>
        
        <form method="POST" action="new_donation.php"><?php echo csrf_field(); ?>
            <div class="form-group">
                <label for="description">Food Description *</label>
                <textarea id="description" name="description" required placeholder="e.g., 10 assorted pastries and 3 loaves of bread"><?php echo old('description'); ?></textarea>
            </div>
            
            <div class="form-group">
                <label for="food_category_id">Food Category *</label>
                <select id="food_category_id" name="food_category_id" required>
                    <option value="">Choose a category</option>
                    <?php foreach ($categories as $category): ?>
                        <option value="<?php echo (int)$category['id']; ?>"<?php echo selected('food_category_id', $category['id']); ?>><?php echo htmlspecialchars($category['name'], ENT_QUOTES, 'UTF-8'); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label for="quantity_value">Quantity *</label>
                <div style="display: flex; gap: 0.5rem;">
                    <input type="number" id="quantity_value" name="quantity_value" required min="0.01" step="any" placeholder="e.g., 40" value="<?php echo old('quantity_value'); ?>" style="flex: 2;">
                    <select id="quantity_unit" name="quantity_unit" required aria-label="Unit" style="flex: 1;">
                        <?php foreach (FOOD_UNITS as $unitKey => $unitLabel): ?>
                            <option value="<?php echo $unitKey; ?>"<?php echo selected('quantity_unit', $unitKey, 'meals'); ?>><?php echo $unitLabel; ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <p style="font-size: 0.85rem; color: #666; margin-top: 0.25rem;">Number of meals (portions) is the most useful for matching you with a nearby NGO.</p>
            </div>
            <div class="form-group">
                <label>Diet Type *</label>
                <div class="checkbox-group">
                    <?php foreach (DIET_TYPES as $dietKey => $dietLabel): ?>
                        <label><input type="radio" name="diet_type" value="<?php echo $dietKey; ?>" required<?php echo (($_POST['diet_type'] ?? '') === $dietKey) ? ' checked' : ''; ?>> <?php echo $dietLabel; ?></label>
                    <?php endforeach; ?>
                </div>
            </div>
            <div class="form-group">
                <label>Other Dietary Information</label>
                <div class="checkbox-group">
                    <label><input type="checkbox" name="is_kosher" value="1"<?php echo checked('is_kosher'); ?>> Kosher</label>
                    <label><input type="checkbox" name="is_gluten_free" value="1"<?php echo checked('is_gluten_free'); ?>> Gluten-Free</label>
                </div>
            </div>
            <div class="form-group">
                <label>Allergen Information (Check all that apply)</label>
                <div class="checkbox-group">
                    <label><input type="checkbox" name="contains_nuts" value="1"<?php echo checked('contains_nuts'); ?>> Contains Nuts</label>
                    <label><input type="checkbox" name="contains_dairy" value="1"<?php echo checked('contains_dairy'); ?>> Contains Dairy</label>
                </div>
            </div>
            <div class="form-group">
                <label for="storage_condition">Storage</label>
                <select id="storage_condition" name="storage_condition">
                    <option value="">Not specified</option>
                    <?php foreach (STORAGE_CONDITIONS as $storageKey => $storageLabel): ?>
                        <option value="<?php echo $storageKey; ?>"<?php echo selected('storage_condition', $storageKey); ?>><?php echo $storageLabel; ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label for="prepared_at">Prepared At (optional)</label>
                <input type="datetime-local" id="prepared_at" name="prepared_at" value="<?php echo old('prepared_at'); ?>">
            </div>
            <div class="form-group">
                <label for="expires_at">Food Safe Until (optional)</label>
                <input type="datetime-local" id="expires_at" name="expires_at" value="<?php echo old('expires_at'); ?>">
                <p style="font-size: 0.85rem; color: #666; margin-top: 0.25rem;">If left blank, the end of the pickup window is used. The donation stops being offered at whichever comes first.</p>
            </div>
            <div class="form-group">
                <label for="pickup_start_time">Pickup Start Time *</label>
                <input type="datetime-local" id="pickup_start_time" name="pickup_start_time" required value="<?php echo old('pickup_start_time'); ?>">
            </div>
            
            <div class="form-group">
                <label for="pickup_end_time">Pickup End Time *</label>
                <input type="datetime-local" id="pickup_end_time" name="pickup_end_time" required value="<?php echo old('pickup_end_time'); ?>">
            </div>
            
            <div class="form-group">
                <label for="pickup_instructions">Pickup Instructions</label>
                <textarea id="pickup_instructions" name="pickup_instructions" placeholder="e.g., Come to the side door and ring the bell"></textarea>
            </div>
            
            <div class="form-group">
                <label><input type="checkbox" name="is_recurring" id="is_recurring" value="1"> Make this a recurring donation</label>
            </div>
            
            <div class="form-group" id="recurrence_options" style="display: none;">
                <label for="recurrence_pattern">Recurrence Pattern</label>
                <select id="recurrence_pattern" name="recurrence_pattern">
                    <option value="daily">Daily</option>
                    <option value="weekly">Weekly</option>
                    <option value="biweekly">Bi-weekly</option>
                    <option value="monthly">Monthly</option>
                </select>
                <p style="font-size: 0.85rem; color: #666; margin-top: 0.5rem;">
                    A new donation will be automatically created after this one expires, with the same details but updated dates.
                </p>
            </div>
            
            <button type="submit" class="btn">Submit Donation</button>
            <a href="dashboard.php" class="btn btn-secondary">Cancel</a>
        </form>
    </div>

    <footer>
        <div class="container">
            <p>&copy; 2025 Community Plate. Reducing food waste, one meal at a time.</p>
        </div>
    </footer>
    
    <script>
        document.getElementById('is_recurring').addEventListener('change', function() {
            const recurrenceOptions = document.getElementById('recurrence_options');
            if (this.checked) {
                recurrenceOptions.style.display = 'block';
                document.getElementById('recurrence_pattern').required = true;
            } else {
                recurrenceOptions.style.display = 'none';
                document.getElementById('recurrence_pattern').required = false;
            }
        });
    </script>
</body>
</html>
