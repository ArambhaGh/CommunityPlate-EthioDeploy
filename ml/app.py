import os
from pathlib import Path
from typing import Any

import joblib
import numpy as np
from fastapi import FastAPI, HTTPException
from pydantic import BaseModel, Field

MODEL_PATH = Path(os.getenv("ML_MODEL_PATH", Path(__file__).parent / "artifacts" / "match_model.joblib"))
app = FastAPI(title="CommunityPlate ML Matching", version="1.0.0")
model = None
model_meta = {}

FEATURES = ["distance", "timeliness", "capacity", "compatibility", "reliability"]

class Candidate(BaseModel):
    recipient_id: int
    factors: dict[str, Any]

class PredictRequest(BaseModel):
    candidates: list[Candidate] = Field(default_factory=list)

@app.on_event("startup")
def load_model():
    global model, model_meta
    if MODEL_PATH.exists():
        artifact = joblib.load(MODEL_PATH)
        model = artifact.get("model")
        model_meta = artifact.get("metadata", {})

@app.get("/health")
def health():
    return {"status": "ok", "model_loaded": model is not None, "model_version": model_meta.get("version")}

@app.post("/predict")
def predict(payload: PredictRequest):
    if model is None:
        raise HTTPException(status_code=503, detail="No trained model is available yet")
    rows = []
    ids = []
    for candidate in payload.candidates:
        ids.append(candidate.recipient_id)
        row = []
        for name in FEATURES:
            value = candidate.factors.get(name, {})
            if isinstance(value, dict):
                value = value.get("value", 0.0)
            row.append(float(value))
        rows.append(row)
    if not rows:
        return {"predictions": [], "model_version": model_meta.get("version")}
    probabilities = model.predict_proba(np.asarray(rows, dtype=float))[:, 1]
    return {
        "predictions": [
            {"recipient_id": rid, "probability": float(prob)}
            for rid, prob in zip(ids, probabilities)
        ],
        "model_version": model_meta.get("version"),
        "training_rows": model_meta.get("training_rows", 0),
    }
