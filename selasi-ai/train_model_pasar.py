import json
import os
import warnings

import joblib
import numpy as np
import pandas as pd
import sklearn
from sklearn.linear_model import LinearRegression
from sklearn.metrics import mean_absolute_error, mean_squared_error

warnings.filterwarnings("ignore")

CURRENT_DIR = os.path.dirname(os.path.abspath(__file__))
DATA_PATH = os.path.join(CURRENT_DIR, "dataset_pasar_new.csv")
MODEL_PATH = os.path.join(CURRENT_DIR, "model_pasar.pkl")
EVAL_PATH = os.path.join(CURRENT_DIR, "model_pasar_eval.json")

print("Versi Scikit-learn:", sklearn.__version__)
print(f"Membaca dataset dari: {DATA_PATH}...")
df_raw = pd.read_csv(DATA_PATH)
print("Jumlah baris transaksi:", len(df_raw))

# 1. Pemeriksaan dataset transaksi (sesuai cell007 .ipynb)
kolom_wajib = ["ID Transaksi", "Tanggal Transaksi", "Jumlah Penjualan (kg)"]
for kolom in kolom_wajib:
    if kolom not in df_raw.columns:
        raise ValueError(f"Kolom {kolom} tidak ditemukan!")

df_trx = df_raw[kolom_wajib].copy()
df_trx.columns = ["id_transaksi", "tanggal", "penjualan_kg"]

df_trx["tanggal"] = pd.to_datetime(df_trx["tanggal"], errors="coerce")
df_trx["penjualan_kg"] = pd.to_numeric(df_trx["penjualan_kg"], errors="coerce")

if df_trx[["tanggal", "penjualan_kg"]].isnull().any().any():
    raise ValueError("Terdapat tanggal tidak valid, data kosong, atau bukan angka.")
if (df_trx["penjualan_kg"] < 0).any():
    raise ValueError("Penjualan tidak boleh negatif.")
if df_trx["id_transaksi"].duplicated().any():
    raise ValueError("Terdapat ID transaksi yang duplikat.")

df_trx = df_trx.sort_values("tanggal").reset_index(drop=True)

# 2. Agregasi menjadi data bulanan (sesuai cell009 .ipynb)
df = (
    df_trx.groupby(df_trx["tanggal"].dt.to_period("M"))
    .agg(
        total_penjualan_kg=("penjualan_kg", "sum"),
        jumlah_transaksi=("id_transaksi", "count"),
    )
    .reset_index()
)
df["tanggal"] = df["tanggal"].dt.to_timestamp()
df["tahun"] = df["tanggal"].dt.year
df["bulan"] = df["tanggal"].dt.month
df = df[["tahun", "bulan", "tanggal", "total_penjualan_kg", "jumlah_transaksi"]]
df = df.sort_values("tanggal").reset_index(drop=True)

rentang_bulan = pd.date_range(
    start=df["tanggal"].min(), end=df["tanggal"].max(), freq="MS"
)
if not df["tanggal"].reset_index(drop=True).equals(
    pd.Series(rentang_bulan, name="tanggal")
):
    raise ValueError("Terdapat bulan yang hilang. Periksa dataset terlebih dahulu.")

print(
    f"Agregasi bulanan berhasil. Jumlah bulan: {len(df)} "
    f"({df['tanggal'].min().strftime('%B %Y')} - {df['tanggal'].max().strftime('%B %Y')})"
)

# 3. Pembuatan fitur lag (sesuai cell014 .ipynb)
data_model = df.copy()
data_model["lag_1"] = data_model["total_penjualan_kg"].shift(1)
data_model["lag_2"] = data_model["total_penjualan_kg"].shift(2)
data_model["lag_3"] = data_model["total_penjualan_kg"].shift(3)
data_model = data_model.dropna().reset_index(drop=True)

fitur = ["lag_1", "lag_2", "lag_3"]
target = "total_penjualan_kg"
X = data_model[fitur]
y = data_model[target]

# 4. Pembagian data latih dan data uji berurutan (sesuai cell016 .ipynb)
JUMLAH_DATA_TEST = 12
batas = len(data_model) - JUMLAH_DATA_TEST
X_train, X_test = X.iloc[:batas], X.iloc[batas:]
y_train, y_test = y.iloc[:batas], y.iloc[batas:]

model_eval = LinearRegression()
model_eval.fit(X_train, y_train)

prediksi_test = np.clip(model_eval.predict(X_test), 0, None)
selisih_test = y_test.values - prediksi_test

mae = float(mean_absolute_error(y_test.values, prediksi_test))
rmse = float(np.sqrt(mean_squared_error(y_test.values, prediksi_test)))
mape = float(np.mean(np.abs(selisih_test / y_test.values)) * 100)

print("\nHASIL EVALUASI MODEL (1 Bulan ke Depan):")
print(f"  MAE  : {mae:.4f} kg")
print(f"  RMSE : {rmse:.4f} kg")
print(f"  MAPE : {mape:.2f} %")


# 5. Evaluasi rolling origin 3 bulan (sesuai cell025 & cell026 .ipynb)
def buat_fitur(data):
    return pd.DataFrame([{
        "lag_1": float(data[-1]),
        "lag_2": float(data[-2]),
        "lag_3": float(data[-3]),
    }])


def prediksi_berulang(mdl, riwayat, jumlah=3):
    riwayat_list = list(riwayat)
    hasil = []
    for _ in range(jumlah):
        X_baru = buat_fitur(riwayat_list)
        nilai = int(round(max(0.0, float(mdl.predict(X_baru)[0]))))
        hasil.append(nilai)
        riwayat_list.append(nilai)
    return hasil


hasil_rolling = []
awal = len(df) - 12
akhir = len(df) - 3

for posisi in range(awal, akhir + 1):
    riwayat = df["total_penjualan_kg"].iloc[:posisi].values
    train_lag = pd.DataFrame({
        "target": riwayat[3:],
        "lag_1": riwayat[2:-1],
        "lag_2": riwayat[1:-2],
        "lag_3": riwayat[:-3],
    })
    model_uji = LinearRegression()
    model_uji.fit(train_lag[fitur], train_lag["target"])
    hasil_pred = prediksi_berulang(model_uji, riwayat, jumlah=3)

    for horizon in range(3):
        hasil_rolling.append({
            "horizon": horizon + 1,
            "aktual_kg": float(df.iloc[posisi + horizon]["total_penjualan_kg"]),
            "prediksi_kg": hasil_pred[horizon],
        })

evaluasi_3_bulan = pd.DataFrame(hasil_rolling)
mae_3_bulan = float(
    mean_absolute_error(evaluasi_3_bulan["aktual_kg"], evaluasi_3_bulan["prediksi_kg"])
)
rmse_3_bulan = float(
    np.sqrt(mean_squared_error(evaluasi_3_bulan["aktual_kg"], evaluasi_3_bulan["prediksi_kg"]))
)
mae_per_horizon = {
    f"bulan_{int(h)}": round(float(mean_absolute_error(g["aktual_kg"], g["prediksi_kg"])), 4)
    for h, g in evaluasi_3_bulan.groupby("horizon")
}

print("\nEVALUASI PREDIKSI TIGA BULAN (Rolling Origin):")
print(f"  MAE  : {mae_3_bulan:.4f} kg")
print(f"  RMSE : {rmse_3_bulan:.4f} kg")

# 6. Model final dilatih menggunakan seluruh data historis (sesuai cell030 .ipynb)
data_final = pd.DataFrame({
    "target": df["total_penjualan_kg"].iloc[3:].values,
    "lag_1": df["total_penjualan_kg"].iloc[2:-1].values,
    "lag_2": df["total_penjualan_kg"].iloc[1:-2].values,
    "lag_3": df["total_penjualan_kg"].iloc[:-3].values,
})

model_final = LinearRegression()
model_final.fit(data_final[fitur], data_final["target"])

joblib.dump(model_final, MODEL_PATH)
print(f"\n✅ SUKSES! Model final berhasil disimpan ke {MODEL_PATH}")

# Simpan metadata evaluasi dan ringkasan historis ke JSON
eval_payload = {
    "algoritma": "Linear Regression",
    "fitur": fitur,
    "horizon_bulan": 3,
    "satuan": "kg",
    "jumlah_transaksi_training": int(len(df_trx)),
    "jumlah_bulan_training": int(len(df)),
    "last_data_date": df["tanggal"].max().strftime("%Y-%m-%d"),
    "koefisien": {
        nama: round(float(nilai), 6) for nama, nilai in zip(fitur, model_final.coef_)
    },
    "intercept": round(float(model_final.intercept_), 6),
    "evaluasi": {
        "mae": round(mae, 4),
        "rmse": round(rmse, 4),
        "mape": round(mape, 2),
        "mae_3_bulan": round(mae_3_bulan, 4),
        "rmse_3_bulan": round(rmse_3_bulan, 4),
        "mae_per_horizon": mae_per_horizon,
    },
    "historis_terakhir_3_bulan": [
        {
            "periode": row["tanggal"].strftime("%Y-%m"),
            "total_penjualan_kg": float(row["total_penjualan_kg"]),
        }
        for _, row in df.tail(3).iterrows()
    ],
    "historis_bulanan": [
        {
            "periode": row["tanggal"].strftime("%Y-%m"),
            "total_penjualan_kg": float(row["total_penjualan_kg"]),
            "jumlah_transaksi": int(row["jumlah_transaksi"]),
        }
        for _, row in df.iterrows()
    ],
}

with open(EVAL_PATH, "w", encoding="utf-8") as f:
    json.dump(eval_payload, f, indent=2, ensure_ascii=False)

print(f"✅ Metadata evaluasi berhasil disimpan ke {EVAL_PATH}")
