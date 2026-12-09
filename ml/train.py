"""Train the CommunityPlate completion-probability model from labelled historical matches.

Input CSV columns: distance,timeliness,capacity,compatibility,reliability,label
The PHP export script produces this file from completed/failed match outcomes.
"""
import argparse
import json
from datetime import datetime, timezone
from pathlib import Path

import joblib
import pandas as pd
from sklearn.ensemble import RandomForestClassifier
from sklearn.impute import SimpleImputer
from sklearn.metrics import accuracy_score, precision_score, recall_score, roc_auc_score
from sklearn.model_selection import train_test_split
from sklearn.pipeline import Pipeline
from sklearn.preprocessing import StandardScaler

FEATURES = ["distance", "timeliness", "capacity", "compatibility", "reliability"]

def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--input", default="data/training_matches.csv")
    parser.add_argument("--output", default="artifacts/match_model.joblib")
    parser.add_argument("--min-rows", type=int, default=40)
    args = parser.parse_args()

    data = pd.read_csv(args.input)
    required = FEATURES + ["label"]
    missing = [c for c in required if c not in data.columns]
    if missing:
        raise SystemExit(f"Missing columns: {', '.join(missing)}")
    data = data[required].dropna(subset=["label"])
    data["label"] = data["label"].astype(int)
    data = data[data["label"].isin([0, 1])]
    class_counts = data["label"].value_counts()
    if len(data) < args.min_rows or data["label"].nunique() < 2 or class_counts.min() < 5:
        raise SystemExit(
            f"Not enough labelled history: {len(data)} rows and class counts "
            f"{class_counts.to_dict()}; need at least {args.min_rows} rows and "
            "at least 5 examples of each outcome. Keep the rule-based fallback active."
        )

    X, y = data[FEATURES], data["label"]
    stratify = y
    X_train, X_test, y_train, y_test = train_test_split(
        X, y, test_size=0.2, random_state=42, stratify=stratify
    )
    pipeline = Pipeline([
        ("imputer", SimpleImputer(strategy="median")),
        ("scale", StandardScaler()),
        ("model", RandomForestClassifier(
            n_estimators=300, max_depth=6, min_samples_leaf=3,
            class_weight="balanced", random_state=42, n_jobs=-1
        )),
    ])
    pipeline.fit(X_train, y_train)
    predicted = pipeline.predict(X_test)
    probs = pipeline.predict_proba(X_test)[:, 1]
    metrics = {
        "accuracy": float(accuracy_score(y_test, predicted)),
        "precision": float(precision_score(y_test, predicted, zero_division=0)),
        "recall": float(recall_score(y_test, predicted, zero_division=0)),
        "roc_auc": float(roc_auc_score(y_test, probs)) if y_test.nunique() == 2 else None,
    }
    output = Path(args.output)
    output.parent.mkdir(parents=True, exist_ok=True)
    metadata = {
        "version": datetime.now(timezone.utc).strftime("cp-%Y%m%dT%H%M%SZ"),
        "trained_at": datetime.now(timezone.utc).isoformat(),
        "training_rows": int(len(data)),
        "positive_rows": int((y == 1).sum()),
        "negative_rows": int((y == 0).sum()),
        "metrics": metrics,
        "features": FEATURES,
    }
    joblib.dump({"model": pipeline, "metadata": metadata}, output)
    print(json.dumps(metadata, indent=2))

if __name__ == "__main__":
    main()
