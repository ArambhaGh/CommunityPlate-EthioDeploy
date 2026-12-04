<?php
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/location_picker.php';
require_once __DIR__ . '/../config/recipient_validation.php';

// Organisation profile fields shared by registration and profile editing.
// $v holds the current values (strings), $categories the active food categories.
function render_recipient_profile_fields(array $v, array $categories)
{
    $val = function ($key, $default = '') use ($v) {
        return e($v[$key] ?? $default);
    };
    ?>
            <div class="form-group">
                <label for="organization_name">Organisation Name *</label>
                <input type="text" id="organization_name" name="organization_name" required maxlength="255" value="<?php echo $val('organization_name'); ?>">
            </div>
            <div class="form-group">
                <label for="phone">Phone Number</label>
                <input type="tel" id="phone" name="phone" maxlength="20" value="<?php echo $val('phone'); ?>">
            </div>
            <div class="form-group">
                <label for="address">Address *</label>
                <textarea id="address" name="address" required maxlength="1000"><?php echo $val('address'); ?></textarea>
            </div>
            <?php echo render_location_picker($v['latitude'] ?? '', $v['longitude'] ?? '', true); ?>
            <div class="form-group">
                <label for="capacity_meals">Capacity: meals you can take in one pickup *</label>
                <input type="number" id="capacity_meals" name="capacity_meals" required min="1" max="1000000" step="1" value="<?php echo $val('capacity_meals'); ?>">
            </div>
            <div class="form-group">
                <label for="max_radius_km">Maximum pickup distance (km)</label>
                <input type="number" id="max_radius_km" name="max_radius_km" min="0.5" max="200" step="any" value="<?php echo $val('max_radius_km', '15'); ?>">
            </div>
            <div class="form-group">
                <label for="diet_requirement">Dietary requirement</label>
                <select id="diet_requirement" name="diet_requirement">
                    <?php foreach (RECIPIENT_DIET_REQUIREMENTS as $key => $label): ?>
                        <option value="<?php echo e($key); ?>"<?php echo (($v['diet_requirement'] ?? 'any') === $key) ? ' selected' : ''; ?>><?php echo e($label); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label>Must avoid</label>
                <div class="checkbox-group">
                    <label><input type="checkbox" name="requires_nut_free" value="1"<?php echo !empty($v['requires_nut_free']) ? ' checked' : ''; ?>> Nuts (never offered food containing nuts)</label>
                    <label><input type="checkbox" name="requires_dairy_free" value="1"<?php echo !empty($v['requires_dairy_free']) ? ' checked' : ''; ?>> Dairy</label>
                </div>
            </div>
            <div class="form-group">
                <label for="preferred_category_id">Preferred food category (optional)</label>
                <select id="preferred_category_id" name="preferred_category_id">
                    <option value="">No preference</option>
                    <?php foreach ($categories as $category): ?>
                        <option value="<?php echo (int)$category['id']; ?>"<?php echo ((string)($v['preferred_category_id'] ?? '') === (string)$category['id']) ? ' selected' : ''; ?>><?php echo e($category['name']); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
    <?php
}
