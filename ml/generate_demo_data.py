"""Create clearly synthetic labelled matching examples for the CommunityPlate demo.

These records are for demonstrating the training pipeline only. They are not real
donation outcomes and must never be mixed with production history.
"""
import argparse
from pathlib import Path

import numpy as np
import pandas as pd

FEATURES = ["distance", "timeliness", "capacity", "compatibility", "reliability"]


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--rows", type=int, default=1200)
    parser.add_argument("--output", default="data/synthetic_demo_matches.csv")
    parser.add_argument("--seed", type=int, default=42)
    args = parser.parse_args()
    if args.rows < 100:
        raise SystemExit("Generate at least 100 rows for a useful demonstration.")

    rng = np.random.default_rng(args.seed)
    distance = rng.uniform(0.02, 1.0, args.rows)
    timeliness = rng.uniform(0.02, 1.0, args.rows)
    capacity = rng.uniform(0.15, 1.0, args.rows)
    compatibility = rng.choice([0.3, 0.6, 1.0], size=args.rows, p=[0.15, 0.2, 0.65])
    reliability = rng.beta(5, 2, args.rows)

    # Synthetic outcome rule with noise. This is deliberately documented and
    # should not be interpreted as a measured real-world completion rate.
    logit = (-2.0 + 1.5 * distance + 2.0 * timeliness + 1.5 * capacity
             + 1.0 * compatibility + 1.3 * reliability)
    probability = 1.0 / (1.0 + np.exp(-logit))
    labels = rng.binomial(1, probability)

    frame = pd.DataFrame({
        "distance": distance,
        "timeliness": timeliness,
        "capacity": capacity,
        "compatibility": compatibility,
        "reliability": reliability,
        "label": labels,
    })
    output = Path(args.output)
    output.parent.mkdir(parents=True, exist_ok=True)
    frame.to_csv(output, index=False)
    print(f"Wrote {len(frame)} SYNTHETIC rows to {output}")
    print(f"Positive labels: {int(labels.sum())}; negative labels: {int((1-labels).sum())}")
    print("NOTICE: these labels are simulated, not observed donation outcomes.")


if __name__ == "__main__":
    main()
