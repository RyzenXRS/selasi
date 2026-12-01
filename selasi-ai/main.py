from fastapi import FastAPI, HTTPException
from fastapi.middleware.cors import CORSMiddleware
from pydantic import BaseModel, Field, field_validator
import joblib
import json
import math
import numpy as np
import pandas as pd
import os
import uvicorn

app = FastAPI(
    title="Selasi AI — Prediksi Panen & Pasar",
    description="API prediksi sisa hari panen (Gradient Boosting) dan prediksi permintaan pasar (Linear Regression)",
    version="1.1.0"
)

# Konfigurasi CORS lengkap
app.add_middleware(
    CORSMiddleware,
    allow_origins=["*"],
    allow_credentials=False,
    allow_methods=["*"],
    allow_headers=["*"],
)

# Load model panen saat server start
BASE_DIR = os.path.dirname(__file__)
MODEL_PATH = os.path.join(BASE_DIR, "model_panen.pkl")
META_PATH = os.path.join(BASE_DIR, "metadata_model_panenselasI.json")
try:
    model = joblib.load(MODEL_PATH)
    print("✅ Model panen berhasil dimuat:", MODEL_PATH)
except Exception as e:
    print("❌ Gagal memuat model panen:", e)
    model = None

meta_panen = {}
if os.path.exists(META_PATH):
    try:
        with open(META_PATH, "r", encoding="utf-8") as f:
            meta_panen = json.load(f)
    except Exception as e:
        print("⚠️ Gagal memuat metadata model panen:", e)

# Load model pasar & metadata evaluasi saat server start
MODEL_PASAR_PATH = os.path.join(BASE_DIR, "model_pasar.pkl")
EVAL_PASAR_PATH = os.path.join(BASE_DIR, "model_pasar_eval.json")
try:
    model_pasar = joblib.load(MODEL_PASAR_PATH)
    print("✅ Model pasar berhasil dimuat:", MODEL_PASAR_PATH)
except Exception as e:
    print("❌ Gagal memuat model pasar:", e)
    model_pasar = None

eval_pasar = {}
if os.path.exists(EVAL_PASAR_PATH):
    try:
        with open(EVAL_PASAR_PATH, "r", encoding="utf-8") as f:
            eval_pasar = json.load(f)
    except Exception as e:
        print("⚠️ Gagal memuat metadata evaluasi pasar:", e)


# Schema input — sesuai fitur dataset training panen
class InputPrediksi(BaseModel):
    umur_tanaman_hari: int = Field(..., ge=21, le=55, description="Umur tanaman saat ini (hari ke-21 s/d 55)")
    jumlah_tanaman: int = Field(..., ge=1, le=500, description="Jumlah tanaman dalam batch")
    nilai_ppm: int = Field(..., ge=200, le=1500, description="Nilai PPM nutrisi larutan")
    nilai_ph: float = Field(..., ge=4.0, le=8.0, description="Nilai pH larutan")
    suhu: float = Field(..., ge=15.0, le=40.0, description="Suhu lingkungan (°C)")
    kondisi_tanaman: str = Field(..., description="sehat | pertumbuhan_lambat | daun_menguning | layu | kutilang")
    kondisi_instalasi: str = Field(..., description="normal | terganggu | rusak")
    kondisi_cuaca: str = Field(..., description="cerah | berawan | mendung | hujan")

    @field_validator("kondisi_tanaman")
    @classmethod
    def validasi_tanaman(cls, v: str) -> str:
        valid = ["sehat", "pertumbuhan_lambat", "daun_menguning", "layu", "kutilang"]
        if v not in valid:
            raise ValueError(f"kondisi_tanaman harus salah satu dari: {valid}")
        return v

    @field_validator("kondisi_instalasi")
    @classmethod
    def validasi_instalasi(cls, v: str) -> str:
        valid = ["normal", "terganggu", "rusak"]
        if v not in valid:
            raise ValueError(f"kondisi_instalasi harus salah satu dari: {valid}")
        return v

    @field_validator("kondisi_cuaca")
    @classmethod
    def validasi_cuaca(cls, v: str) -> str:
        valid = ["cerah", "berawan", "mendung", "hujan"]
        if v not in valid:
            raise ValueError(f"kondisi_cuaca harus salah satu dari: {valid}")
        return v


# Schema input — prediksi permintaan pasar (Linear Regression lag_1, lag_2, lag_3)
class InputPrediksiPasar(BaseModel):
    historis: list[float] = Field(
        ...,
        min_length=3,
        description="Minimal 3 total penjualan bulanan (kg) berurutan kronologis (terlama ke terbaru)"
    )
    last_period: str | None = Field(
        default=None,
        description="Periode bulan terakhir format YYYY-MM, opsional"
    )

    @field_validator("historis")
    @classmethod
    def validasi_historis(cls, v: list[float]) -> list[float]:
        for val in v:
            if not math.isfinite(val) or val < 0:
                raise ValueError("Semua nilai penjualan historis harus berupa angka >= 0.")
        return v


def tambah_bulan(periode_ym: str, offset: int) -> str | None:
    try:
        parts = periode_ym.strip().split("-")
        tahun = int(parts[0])
        bulan = int(parts[1])
        total_bulan = (tahun * 12 + (bulan - 1)) + offset
        return f"{total_bulan // 12:04d}-{(total_bulan % 12) + 1:02d}"
    except Exception:
        return None


@app.get("/")
def root():
    return {
        "status": "ok",
        "message": "Selasi AI Prediksi Panen & Pasar berjalan.",
        "docs": "/docs"
    }


@app.get("/health")
def health():
    return {
        "model_loaded": model is not None,
        "model_path": MODEL_PATH,
        "model_pasar_loaded": model_pasar is not None,
        "model_pasar_path": MODEL_PASAR_PATH,
    }


@app.get("/predict-pasar/health")
def health_pasar():
    return {
        "model_loaded": model_pasar is not None,
        "model_path": MODEL_PASAR_PATH,
        "algoritma": "Linear Regression",
        "evaluasi": eval_pasar.get("evaluasi", {}),
        "historis_bulanan": eval_pasar.get("historis_bulanan", []),
    }


@app.post("/predict")
def prediksi(data: InputPrediksi):
    if model is None:
        raise HTTPException(
            status_code=503,
            detail="Model belum dimuat. Pastikan file model_panen.pkl tersedia."
        )

    # Buat DataFrame sesuai urutan kolom saat training
    df = pd.DataFrame([{
        "umur_tanaman_hari":  data.umur_tanaman_hari,
        "jumlah_tanaman":     data.jumlah_tanaman,
        "nilai_ppm":          data.nilai_ppm,
        "nilai_ph":           data.nilai_ph,
        "suhu":               data.suhu,
        "kondisi_tanaman":    data.kondisi_tanaman,
        "kondisi_instalasi":  data.kondisi_instalasi,
        "kondisi_cuaca":      data.kondisi_cuaca,
    }])

    pred_raw = float(model.predict(df)[0])
    sisa_hari = max(0, int(round(pred_raw)))
    estimasi_total = data.umur_tanaman_hari + sisa_hari

    kuantil = meta_panen.get("residual_kuantil", {})
    q10 = float(kuantil.get("q10", -2.0))
    q90 = float(kuantil.get("q90", 2.0))
    batas_bawah = max(0, int(round(pred_raw + q10)))
    batas_atas = max(batas_bawah, int(round(pred_raw + q90)))
    rentang_estimasi = f"{batas_bawah} - {batas_atas} hari" if batas_bawah != batas_atas else f"{batas_bawah} hari"

    if sisa_hari <= 2 or batas_bawah == 0:
        status = "Siap Panen"
        keterangan = (
            f"Tanaman siap dipanen sekarang (estimasi sisa {sisa_hari} hari, "
            f"rentang {rentang_estimasi}, perkiraan umur total ~{estimasi_total} hari)."
        )
    elif sisa_hari <= 7:
        status = "Mendekati Siap Panen"
        keterangan = (
            f"Tanaman mendekati masa panen dalam ~{sisa_hari} hari lagi "
            f"(rentang estimasi {rentang_estimasi}, perkiraan umur total ~{estimasi_total} hari)."
        )
    else:
        status = "Belum Siap"
        keterangan = (
            f"Tanaman diperkirakan siap panen dalam ~{sisa_hari} hari lagi "
            f"(rentang estimasi {rentang_estimasi}, perkiraan umur total ~{estimasi_total} hari)."
        )

    return {
        "sisa_hari_panen":     sisa_hari,
        "prediksi_raw":        round(pred_raw, 4),
        "batas_bawah_hari":    batas_bawah,
        "batas_atas_hari":     batas_atas,
        "estimasi_total_umur": estimasi_total,
        "rentang_panen":       rentang_estimasi,
        "status_kesiapan":     status,
        "keterangan":          keterangan,
    }


@app.post("/predict-pasar")
def prediksi_pasar(data: InputPrediksiPasar):
    if model_pasar is None:
        raise HTTPException(
            status_code=503,
            detail="Model prediksi pasar belum dimuat. Pastikan file model_pasar.pkl tersedia."
        )

    riwayat = [float(x) for x in data.historis]
    hasil_prediksi = []

    for i in range(3):
        X_baru = pd.DataFrame([{
            "lag_1": riwayat[-1],
            "lag_2": riwayat[-2],
            "lag_3": riwayat[-3],
        }])
        nilai = int(round(max(0.0, float(model_pasar.predict(X_baru)[0]))))
        riwayat.append(nilai)

        item = {
            "horizon": i + 1,
            "prediksi_penjualan_kg": nilai,
        }
        if data.last_period:
            periode_pred = tambah_bulan(data.last_period, i + 1)
            if periode_pred:
                item["periode"] = periode_pred
        hasil_prediksi.append(item)

    return {
        "prediksi": hasil_prediksi,
        "algoritma": "Linear Regression",
        "fitur": ["lag_1", "lag_2", "lag_3"],
        "horizon_bulan": 3,
        "satuan": "kg",
        "evaluasi": eval_pasar.get("evaluasi", {}),
        "last_data_date": data.last_period or eval_pasar.get("last_data_date"),
        "training_info": {
            "jumlah_transaksi": eval_pasar.get("jumlah_transaksi_training"),
            "jumlah_bulan": eval_pasar.get("jumlah_bulan_training"),
            "last_training_date": eval_pasar.get("last_data_date"),
        },
    }


if __name__ == "__main__":
    uvicorn.run("main:app", host="0.0.0.0", port=8001, reload=True)
