<?php
/**
 * Equipment inventory (SPEC.md section 7.2).
 *
 * @var list<array{code: string, name: string, department: string, location: string, availability: \MedAsset\Availability}> $equipment
 */

use MedAsset\Availability;

use function MedAsset\Web\e;
use function MedAsset\Web\page_url;
?>
<section aria-labelledby="inventory-title">
    <h1 id="inventory-title">Equipment Inventory</h1>

    <?php if ($equipment === []): ?>
        <p class="message">No equipment is registered.</p>
    <?php else: ?>
        <table class="inventory">
            <caption class="visually-hidden">Equipment with department, location and availability</caption>
            <thead>
            <tr>
                <th scope="col">Code</th>
                <th scope="col">Name</th>
                <th scope="col">Department</th>
                <th scope="col">Location</th>
                <th scope="col">Availability</th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($equipment as $item): ?>
                <tr>
                    <td data-label="Code"><a href="<?= e(page_url('equipment') . '&id=' . $item['id']) ?>"><?= e($item['code']) ?></a></td>
                    <td data-label="Name"><?= e($item['name']) ?></td>
                    <td data-label="Department"><?= e($item['department']) ?></td>
                    <td data-label="Location"><?= e($item['location']) ?></td>
                    <td data-label="Availability">
                        <span class="status status--<?= $item['availability'] === Availability::Available ? 'available' : 'unavailable' ?>">
                            <?= e($item['availability']->value) ?>
                        </span>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</section>
