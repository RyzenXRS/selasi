"""
Training model prediksi sisa hari panen (Gradient Boosting Regressor).

Isi skrip ini mengikuti notebook `prediksi_panen_gradient_boosting.ipynb`
tahap demi tahap (Tahap 3 - 15 dan 17), tanpa grafik, supaya bisa dijalankan
di server. Keluaran yang dipakai API (app.py):

    model_panen.pkl                       pipeline lengkap (preprocessing + model)
    metadata_model_panenselasI.json       hyperparameter, metrik, dan kuantil residual

Cara pakai:
    1. Letakkan dataset_panen.csv di folder yang sama dengan skrip ini
    2. python train_model.py
"""
import json
import os
import warnings

import joblib
import numpy as np
import pandas as pd
import sklearn
from scipy.stats import loguniform, randint, uniform
from sklearn.compose import ColumnTransformer
from sklearn.dummy import DummyRegressor
from sklearn.ensemble import GradientBoostingRegressor
from sklearn.impute import SimpleImputer
from sklearn.metrics import mean_absolute_error, mean_squared_error, r2_score
from sklearn.model_selection import (
    KFold,
    RandomizedSearchCV,
    cross_validate,
    train_test_split,
)
from sklearn.pipeline import Pipeline
from sklearn.preprocessing import OneHotEncoder
from sklearn.utils.validation import check_is_fitted

warnings.filterwarnings("ignore")
pd.set_option("display.max_columns", None)
pd.set_option("display.width", 200)

RANDOM_STATE = 42
CURRENT_DIR = os.path.dirname(os.path.abspath(__file__))
DATA_PATH = os.path.join(CURRENT_DIR, "dataset_panen.csv")
MODEL_PATH = os.path.join(CURRENT_DIR, "model_panen.pkl")
METADATA_PATH = os.path.join(CURRENT_DIR, "metadata_model_panenselasI.json")
EVALUATION_PATH = os.path.join(CURRENT_DIR, "hasil_evaluasi_model_selasI.csv")
TEST_PREDICTION_PATH = os.path.join(CURRENT_DIR, "hasil_prediksi_data_uji_selasI.csv")


def main():
    print("Versi Scikit-learn:", sklearn.__version__)

    # ------------------------------------------------------------------
    # TAHAP 2-3: Membaca dan memvalidasi dataset
    # ------------------------------------------------------------------
    print(f"Membaca dataset dari: {DATA_PATH}")
    df = pd.read_csv(DATA_PATH)

    expected_columns = [
        "umur_tanaman_hari", "jumlah_tanaman", "nilai_ppm", "nilai_ph", "suhu",
        "kondisi_tanaman", "kondisi_instalasi", "kondisi_cuaca", "sisa_hari_panen",
    ]
    numeric_columns = [
        "umur_tanaman_hari", "jumlah_tanaman", "nilai_ppm",
        "nilai_ph", "suhu", "sisa_hari_panen",
    ]
    categorical_columns = ["kondisi_tanaman", "kondisi_instalasi", "kondisi_cuaca"]
    valid_categories = {
        "kondisi_tanaman": ["sehat", "pertumbuhan_lambat", "daun_menguning", "layu", "kutilang"],
        "kondisi_instalasi": ["normal", "terganggu", "rusak"],
        "kondisi_cuaca": ["cerah", "berawan", "mendung", "hujan"],
    }

    print("Jumlah baris:", df.shape[0], "| Jumlah kolom:", df.shape[1])
    print("Missing values:\n", df.isnull().sum().to_string())
    print("Jumlah data duplikat:", df.duplicated().sum())
    for col in categorical_columns:
        print(f"\nDistribusi {col}:\n{df[col].value_counts(dropna=False).to_string()}")

    missing_columns = [c for c in expected_columns if c not in df.columns]
    extra_columns = [c for c in df.columns if c not in expected_columns]

    assert len(missing_columns) == 0, f"Kolom berikut belum tersedia: {missing_columns}"
    assert len(extra_columns) == 0, f"Terdapat kolom tambahan: {extra_columns}"

    for col in numeric_columns:
        assert pd.api.types.is_numeric_dtype(df[col]), f"Kolom {col} harus bertipe numerik."
        assert np.isfinite(df[col].dropna()).all(), f"Kolom {col} memiliki nilai tak hingga."

    assert df["sisa_hari_panen"].notna().all(), "Target memiliki missing value."
    assert (df["sisa_hari_panen"] > 0).all(), "Target harus bernilai positif."
    assert np.allclose(df["sisa_hari_panen"], np.round(df["sisa_hari_panen"])), \
        "Target harus berupa bilangan bulat."

    for col, allowed in valid_categories.items():
        invalid = set(df[col].dropna().unique()) - set(allowed)
        assert len(invalid) == 0, f"Kategori tidak valid pada {col}: {invalid}"

    assert len(df) > 0, "Dataset kosong."
    print("\nSeluruh pemeriksaan struktur dan kategori berhasil.")

    # ------------------------------------------------------------------
    # TAHAP 5: Fitur dan target
    # ------------------------------------------------------------------
    feature_columns = [
        "umur_tanaman_hari", "jumlah_tanaman", "nilai_ppm", "nilai_ph", "suhu",
        "kondisi_tanaman", "kondisi_instalasi", "kondisi_cuaca",
    ]
    target_column = "sisa_hari_panen"

    X = df[feature_columns].copy()
    y = df[target_column].copy()

    # ------------------------------------------------------------------
    # TAHAP 6: Preprocessing (tanpa scaling, sesuai notebook)
    # ------------------------------------------------------------------
    numeric_features = ["umur_tanaman_hari", "jumlah_tanaman", "nilai_ppm", "nilai_ph", "suhu"]
    categorical_features = ["kondisi_tanaman", "kondisi_instalasi", "kondisi_cuaca"]

    numeric_transformer = Pipeline(steps=[
        ("imputer", SimpleImputer(strategy="median")),
    ])
    categorical_transformer = Pipeline(steps=[
        ("imputer", SimpleImputer(strategy="most_frequent")),
        ("onehot", OneHotEncoder(handle_unknown="ignore", sparse_output=False)),
    ])
    preprocessor = ColumnTransformer(
        transformers=[
            ("num", numeric_transformer, numeric_features),
            ("cat", categorical_transformer, categorical_features),
        ],
        remainder="drop",
    )

    # ------------------------------------------------------------------
    # TAHAP 7: Pembagian data latih dan uji (80:20)
    # ------------------------------------------------------------------
    X_train, X_test, y_train, y_test = train_test_split(
        X, y, test_size=0.20, random_state=RANDOM_STATE
    )
    print(f"\nTotal dataset: {len(X)} | Data latih: {len(X_train)} | Data uji: {len(X_test)}")

    # ------------------------------------------------------------------
    # TAHAP 8: Baseline dan Gradient Boosting awal (5-fold CV)
    # ------------------------------------------------------------------
    cv = KFold(n_splits=5, shuffle=True, random_state=RANDOM_STATE)
    scoring = {
        "mae": "neg_mean_absolute_error",
        "mse": "neg_mean_squared_error",
        "r2": "r2",
    }

    def summarize_cv(pipeline, name):
        s = cross_validate(pipeline, X_train, y_train, cv=cv, scoring=scoring, n_jobs=-1)
        return {
            "Model": name,
            "MAE CV Mean": (-s["test_mae"]).mean(),
            "MAE CV Std": (-s["test_mae"]).std(),
            "RMSE CV Mean": np.sqrt(-s["test_mse"]).mean(),
            "RMSE CV Std": np.sqrt(-s["test_mse"]).std(),
            "R2 CV Mean": s["test_r2"].mean(),
        }

    baseline_pipeline = Pipeline([
        ("preprocessor", preprocessor),
        ("model", DummyRegressor(strategy="median")),
    ])
    gb_initial_pipeline = Pipeline([
        ("preprocessor", preprocessor),
        ("model", GradientBoostingRegressor(
            n_estimators=200,
            learning_rate=0.05,
            max_depth=2,
            min_samples_split=4,
            min_samples_leaf=2,
            loss="squared_error",
            random_state=RANDOM_STATE,
        )),
    ])
    initial_cv_df = pd.DataFrame([
        summarize_cv(baseline_pipeline, "Dummy (baseline)"),
        summarize_cv(gb_initial_pipeline, "Gradient Boosting (awal)"),
    ])
    print("\nHASIL 5-FOLD CV: BASELINE VS GRADIENT BOOSTING AWAL")
    print(initial_cv_df.round(4).to_string(index=False))

    # ------------------------------------------------------------------
    # TAHAP 9: Kurva pembelajaran (jumlah pohon optimal, hanya informasi)
    # ------------------------------------------------------------------
    X_tr, X_val, y_tr, y_val = train_test_split(
        X_train, y_train, test_size=0.20, random_state=RANDOM_STATE
    )
    prep_lc = ColumnTransformer(
        transformers=[
            ("num", numeric_transformer, numeric_features),
            ("cat", categorical_transformer, categorical_features),
        ]
    )
    X_tr_t = prep_lc.fit_transform(X_tr)
    X_val_t = prep_lc.transform(X_val)

    N_MAX = 600
    gb_curve = GradientBoostingRegressor(
        n_estimators=N_MAX,
        learning_rate=0.05,
        max_depth=3,
        subsample=0.8,
        random_state=RANDOM_STATE,
    ).fit(X_tr_t, y_tr)

    val_err = [mean_squared_error(y_val, p) for p in gb_curve.staged_predict(X_val_t)]
    best_iter = int(np.argmin(val_err)) + 1
    print("\nJumlah pohon dengan error validasi terendah:", best_iter)
    print("RMSE validasi pada titik tersebut:", round(float(np.sqrt(min(val_err))), 4), "hari")

    # ------------------------------------------------------------------
    # TAHAP 10: Hyperparameter tuning (RandomizedSearchCV, 5-fold, metrik MAE)
    # ------------------------------------------------------------------
    gb_pipeline = Pipeline([
        ("preprocessor", preprocessor),
        ("model", GradientBoostingRegressor(random_state=RANDOM_STATE)),
    ])
    param_distributions = {
        "model__n_estimators": randint(100, 601),
        "model__learning_rate": loguniform(0.01, 0.2),
        "model__max_depth": randint(2, 6),
        "model__subsample": uniform(0.6, 0.4),  # 0.6 - 1.0
        "model__min_samples_split": randint(2, 21),
        "model__min_samples_leaf": randint(1, 11),
        "model__max_features": [None, "sqrt", 0.8],
        "model__loss": ["squared_error", "huber", "absolute_error"],
    }

    print("\nHyperparameter tuning (40 iterasi, 5-fold CV)...")
    search = RandomizedSearchCV(
        estimator=gb_pipeline,
        param_distributions=param_distributions,
        n_iter=40,
        scoring={"mae": "neg_mean_absolute_error", "mse": "neg_mean_squared_error"},
        refit="mae",
        cv=cv,
        random_state=RANDOM_STATE,
        n_jobs=-1,
        verbose=1,
        return_train_score=False,
    )
    search.fit(X_train, y_train)

    print("\nHyperparameter terbaik:")
    for k, v in search.best_params_.items():
        print(f"  {k.replace('model__', '')}: {v}")
    print("MAE CV terbaik:", round(-search.best_score_, 4), "hari")

    # ------------------------------------------------------------------
    # TAHAP 11: Model final
    # ------------------------------------------------------------------
    final_model = search.best_estimator_
    check_is_fitted(final_model.named_steps["model"])
    print("\nModel final:", final_model.named_steps["model"])

    # ------------------------------------------------------------------
    # TAHAP 12: Evaluasi (CV, data latih vs data uji, baseline)
    # ------------------------------------------------------------------
    cv_final = summarize_cv(final_model, "Gradient Boosting (tuned)")
    print("\n5-FOLD CROSS-VALIDATION MODEL FINAL")
    print(pd.DataFrame([cv_final]).round(4).to_string(index=False))

    def evaluate(model, X_, y_):
        pred = model.predict(X_)
        err = np.abs(y_.values - pred)
        return {
            "MAE": mean_absolute_error(y_, pred),
            "RMSE": float(np.sqrt(mean_squared_error(y_, pred))),
            "R2 Score": r2_score(y_, pred),
            "Akurasi ±1 hari (%)": float((err <= 1).mean() * 100),
            "Akurasi ±2 hari (%)": float((err <= 2).mean() * 100),
        }

    baseline_pipeline.fit(X_train, y_train)

    evaluation_df = pd.DataFrame([
        {"Model": "Gradient Boosting - Data Latih", **evaluate(final_model, X_train, y_train)},
        {"Model": "Gradient Boosting - Data Uji", **evaluate(final_model, X_test, y_test)},
        {"Model": "Dummy (baseline) - Data Uji", **evaluate(baseline_pipeline, X_test, y_test)},
    ])
    print("\nHASIL EVALUASI")
    print(evaluation_df.round(4).to_string(index=False))

    y_pred_best = final_model.predict(X_test)
    test_row = evaluation_df.iloc[1]
    train_row = evaluation_df.iloc[0]
    gap = test_row["MAE"] - train_row["MAE"]
    print(f"\nSelisih MAE uji - latih: {gap:.3f} hari")
    if gap > 0.5 * train_row["MAE"] and gap > 0.3:
        print("Selisih cukup besar, ada indikasi overfitting.")
    else:
        print("Selisih kecil, tidak ada indikasi overfitting yang berarti.")

    # ------------------------------------------------------------------
    # TAHAP 13: Residual data uji (dipakai API untuk rentang estimasi)
    # ------------------------------------------------------------------
    residuals = y_test.values - y_pred_best
    residual_q10 = float(np.quantile(residuals, 0.10))
    residual_q90 = float(np.quantile(residuals, 0.90))
    print(f"\nRata-rata residual (bias): {residuals.mean():.3f} hari")
    print(f"Simpangan baku residual  : {residuals.std():.3f} hari")
    print(f"Kuantil residual 10% / 90%: {residual_q10:.4f} / {residual_q90:.4f}")

    # ------------------------------------------------------------------
    # TAHAP 15: Simpan pipeline lengkap + metadata
    # ------------------------------------------------------------------
    joblib.dump(final_model, MODEL_PATH)

    metadata = {
        "algoritma": "GradientBoostingRegressor",
        "versi_sklearn": sklearn.__version__,
        "fitur": feature_columns,
        "target": target_column,
        "hyperparameter": {
            k.replace("model__", ""): (v.item() if hasattr(v, "item") else v)
            for k, v in search.best_params_.items()
        },
        "metrik_data_uji": {
            k: round(float(v), 4)
            for k, v in evaluation_df.iloc[1].items() if k != "Model"
        },
        # Dipakai API untuk menghitung rentang estimasi (sama seperti Tahap 16)
        "residual_kuantil": {
            "q10": residual_q10,
            "q90": residual_q90,
        },
    }
    with open(METADATA_PATH, "w", encoding="utf-8") as f:
        json.dump(metadata, f, indent=4, ensure_ascii=False)

    # ------------------------------------------------------------------
    # TAHAP 17: Simpan hasil evaluasi dan prediksi data uji
    # ------------------------------------------------------------------
    evaluation_df.to_csv(EVALUATION_PATH, index=False, encoding="utf-8-sig")

    test_prediction_df = X_test.reset_index(drop=True).copy()
    test_prediction_df["nilai_aktual"] = y_test.reset_index(drop=True)
    test_prediction_df["nilai_prediksi"] = y_pred_best
    test_prediction_df["residual"] = (
        test_prediction_df["nilai_aktual"] - test_prediction_df["nilai_prediksi"]
    )
    test_prediction_df.to_csv(TEST_PREDICTION_PATH, index=False, encoding="utf-8-sig")

    print("\nSUKSES. File yang dihasilkan:")
    for path in (MODEL_PATH, METADATA_PATH, EVALUATION_PATH, TEST_PREDICTION_PATH):
        print("  -", path)


if __name__ == "__main__":
    main()
