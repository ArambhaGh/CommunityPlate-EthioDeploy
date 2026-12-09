<?php
require_once __DIR__ . '/../../src/Services/OutcomeRankingModel.php';

$reflection = new ReflectionClass('OutcomeRankingModel');
$model = $reflection->newInstanceWithoutConstructor();
$demo = $model->demo();
$again = $model->demo();
t('synthetic demo fits 80 examples and tests on 20 held-out examples', $demo['training_examples'] === 80 && $demo['test_examples'] === 20);
t('synthetic demo is marked isolated from production model and outcomes', $demo['synthetic'] && !$demo['production_data_used'] && !$demo['production_model_changed']);
t('synthetic demo is repeatable and reports useful held-out accuracy', $demo === $again && $demo['test_accuracy_percent'] >= 70 && $demo['test_accuracy_percent'] <= 100);
t('synthetic demo returns a coefficient for every matching feature', count($demo['coefficients']) === count(OutcomeRankingModel::FEATURES));
