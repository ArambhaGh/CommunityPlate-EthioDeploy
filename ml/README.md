# CommunityPlate ML matching service

This is an optional Python sidecar for supervised prediction of successful donation completion. PHP remains responsible for eligibility/safety filters and database writes.

## Setup

```bash
cd ml
python3 -m venv .venv
source .venv/bin/activate
pip install -r requirements.txt
```

## Export and train

From the project root, with the application database configured:

```bash
mkdir -p ml/data ml/artifacts
php ml/export_training_data.php > ml/data/training_matches.csv
cd ml
python train.py --input data/training_matches.csv --output artifacts/match_model.joblib
```

Training intentionally refuses to create a model until it has at least 40 labelled rows and both outcome classes. This avoids pretending that synthetic data is a trained model. The export labels only accepted-and-completed as positive and accepted-and-expired / withdrawn as negative; suggested or merely declined matches are not treated as failed collections.

## Website-integrated synthetic demo (no database required)

The current CommunityPlate PHP website exposes a database-free demonstration at
`/ml-demo`. It generates temporary NGO candidate scenarios in the browser and
sends them through the PHP same-origin proxy to the ML prediction service. It
does not read from or write to the application database.

From the repository root:

```bash
cd ml
python3 -m venv .venv
source .venv/bin/activate
pip install -r requirements.txt
python generate_demo_data.py --rows 1200 --output data/synthetic_demo_matches.csv
python train.py --input data/synthetic_demo_matches.csv --output artifacts/match_model.joblib
uvicorn app:app --host 127.0.0.1 --port 8001
```

Configure the PHP runtime with
`COMMUNITYPLATE_ML_URL=http://127.0.0.1:8001/predict`, then open
`https://your-communityplate-site.example/ml-demo` (or your local site URL).

The synthetic generator creates simulated labels from an explicitly documented
probability rule. The resulting model is a demonstration of the ML pipeline,
not a model validated on real food redistribution outcomes. Do not report
synthetic metrics as real-world accuracy. Production matching continues to use
the existing database-backed workflow and deterministic fallback when the
optional ML service is unavailable.

## Run the API

```bash
uvicorn app:app --host 127.0.0.1 --port 8001
```

Set `COMMUNITYPLATE_ML_URL=http://127.0.0.1:8001/predict` in the PHP runtime environment. If using Docker, build from this directory and mount the trained artifact:

```bash
docker build -t communityplate-ml .
docker run --rm -p 127.0.0.1:8001:8001 -v "$PWD/artifacts:/app/artifacts:ro" communityplate-ml
```

The service should remain on a private/local network and should not be exposed publicly without authentication and network controls. If no trained model is available or the service is unavailable, PHP safely retains its existing explainable ranking.

## Important data caveat

The current matches table stores the five factor values in `score_breakdown`, so this first version trains on those recorded factor snapshots and actual outcomes. It does not invent labels. The model predicts completion probability from the historical matching factors; it is not a food-quality, safety, or expiry classifier. Hard dietary, allergen, verification, capacity, radius and deadline checks remain in PHP and cannot be overridden by ML.
