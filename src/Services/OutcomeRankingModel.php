<?php

/**
 * Small supervised learning-to-rank layer for match outcomes.
 *
 * It learns from real match snapshots only. Safety and eligibility remain the
 * responsibility of MatchingEngine; this model only reorders eligible rows.
 */
class OutcomeRankingModel
{
    const FEATURES = ['distance', 'timeliness', 'capacity', 'compatibility', 'reliability'];
    const MIN_TOTAL = 20;
    const MIN_PER_CLASS = 5;

    private $conn;

    public function __construct(PDO $conn)
    {
        $this->conn = $conn;
    }

    private function samples()
    {
        $sql = "SELECT m.score_breakdown, m.status, d.lifecycle_status
                FROM matches m JOIN donations d ON d.id = m.donation_id
                WHERE m.score_breakdown IS NOT NULL
                  AND (m.status IN ('rejected', 'withdrawn')
                       OR (m.status = 'accepted' AND d.lifecycle_status = 'completed'))";
        $rows = $this->conn->query($sql)->fetchAll(PDO::FETCH_ASSOC);
        $samples = [];
        foreach ($rows as $row) {
            $detail = json_decode($row['score_breakdown'], true);
            if (!is_array($detail) || !isset($detail['factors']) || !is_array($detail['factors'])) continue;
            $x = [];
            $valid = true;
            foreach (self::FEATURES as $name) {
                $value = $detail['factors'][$name]['value'] ?? null;
                if (!is_numeric($value) || (float)$value < 0 || (float)$value > 1) { $valid = false; break; }
                $x[] = (float)$value;
            }
            if (!$valid) continue;
            $positive = $row['status'] === 'accepted' && $row['lifecycle_status'] === 'completed';
            $samples[] = ['x' => $x, 'y' => $positive ? 1.0 : 0.0];
        }
        return $samples;
    }

    public function status()
    {
        $samples = $this->samples();
        $positive = count(array_filter($samples, function ($s) { return $s['y'] === 1.0; }));
        $negative = count($samples) - $positive;
        $config = [];
        try {
            foreach ($this->conn->query("SELECT config_key, config_value FROM matching_config WHERE config_key LIKE 'ml_%'") as $row) {
                $config[$row['config_key']] = (float)$row['config_value'];
            }
        } catch (Throwable $e) {
            // A missing config table is handled by the normal schema readiness path.
        }
        $active = !empty($config['ml_active']) && count(self::FEATURES) === count(array_filter(self::FEATURES, function ($f) use ($config) { return isset($config['ml_' . $f]); }));
        return [
            'model_type' => 'Regularized logistic regression',
            'active' => $active,
            'training_examples' => count($samples),
            'positive_examples' => $positive,
            'negative_examples' => $negative,
            'minimum_examples' => self::MIN_TOTAL,
            'minimum_per_class' => self::MIN_PER_CLASS,
            'features' => self::FEATURES,
            'coefficients' => $active ? array_combine(self::FEATURES, array_map(function ($feature) use ($config) { return round($config['ml_' . $feature], 4); }, self::FEATURES)) : null,
            'intercept' => $active ? round($config['ml_bias'] ?? 0, 4) : null,
            'message' => $active
                ? 'Learned ranking is active and trained from recorded match outcomes.'
                : 'Not enough recorded outcomes yet. The explainable score remains active until there are at least 20 examples, including 5 completed and 5 declined or withdrawn matches.',
        ];
    }

    /** Fit regularized logistic regression with batch gradient descent and save coefficients. */
    public function train()
    {
        $samples = $this->samples();
        $positives = count(array_filter($samples, function ($s) { return $s['y'] === 1.0; }));
        $negatives = count($samples) - $positives;
        if (count($samples) < self::MIN_TOTAL || $positives < self::MIN_PER_CLASS || $negatives < self::MIN_PER_CLASS) {
            return $this->status();
        }

        $weights = array_fill(0, count(self::FEATURES), 0.0);
        $prior = max(0.01, min(0.99, $positives / count($samples)));
        $bias = log($prior / (1 - $prior));
        $rate = 0.25;
        $regularization = 0.02;
        $n = count($samples);
        for ($epoch = 0; $epoch < 500; $epoch++) {
            $grad = array_fill(0, count($weights), 0.0);
            $biasGrad = 0.0;
            foreach ($samples as $sample) {
                $z = $bias;
                foreach ($weights as $i => $weight) $z += $weight * $sample['x'][$i];
                $p = 1 / (1 + exp(-max(-30, min(30, $z))));
                $error = $p - $sample['y'];
                $biasGrad += $error;
                foreach ($weights as $i => $weight) $grad[$i] += $error * $sample['x'][$i];
            }
            $bias -= $rate * $biasGrad / $n;
            foreach ($weights as $i => $weight) $weights[$i] -= $rate * (($grad[$i] / $n) + $regularization * $weight);
        }

        $values = ['ml_active' => 1, 'ml_trained_examples' => $n, 'ml_positive_examples' => $positives, 'ml_negative_examples' => $negatives, 'ml_bias' => $bias];
        foreach (self::FEATURES as $i => $feature) $values['ml_' . $feature] = $weights[$i];
        $upsert = $this->conn->prepare('INSERT INTO matching_config (config_key, config_value, description) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE config_value = VALUES(config_value), description = VALUES(description)');
        foreach ($values as $key => $value) $upsert->execute([$key, $value, 'Learned ranking model metadata or coefficient']);
        return $this->status();
    }

    /** Apply learned probabilities only to rows that already passed hard safety filters. */
    public function reorder(array $ranked)
    {
        if (!$ranked) return ['ranked' => $ranked, 'active' => false];
        $config = [];
        try {
            foreach ($this->conn->query("SELECT config_key, config_value FROM matching_config WHERE config_key LIKE 'ml_%'") as $row) $config[$row['config_key']] = (float)$row['config_value'];
        } catch (Throwable $e) { return ['ranked' => $ranked, 'active' => false]; }
        if (empty($config['ml_active'])) return ['ranked' => $ranked, 'active' => false];
        foreach (self::FEATURES as $feature) {
            if (!isset($config['ml_' . $feature])) return ['ranked' => $ranked, 'active' => false];
        }
        foreach ($ranked as $row) {
            foreach (self::FEATURES as $feature) {
                if (!isset($row['factors'][$feature]['value'])) return ['ranked' => $ranked, 'active' => false];
            }
        }
        foreach ($ranked as &$row) {
            $z = $config['ml_bias'] ?? 0.0;
            foreach (self::FEATURES as $feature) {
                $z += $config['ml_' . $feature] * (float)$row['factors'][$feature]['value'];
            }
            $probability = 1 / (1 + exp(-max(-30, min(30, $z))));
            $row['ml_probability'] = round($probability * 100, 1);
            $row['reasons'][] = sprintf('Outcome model estimate: %.1f%%, learned from past completed and declined matches', $row['ml_probability']);
        }
        unset($row);
        usort($ranked, function ($a, $b) {
            if ($a['ml_probability'] !== $b['ml_probability']) return $a['ml_probability'] > $b['ml_probability'] ? -1 : 1;
            if ($a['score'] !== $b['score']) return $a['score'] > $b['score'] ? -1 : 1;
            return $a['recipient_id'] <=> $b['recipient_id'];
        });
        foreach ($ranked as $i => &$row) $row['rank'] = $i + 1;
        unset($row);
        return ['ranked' => $ranked, 'active' => true];
    }
}
