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
from sklearn.model_selection import KFold, RandomizedSearchCV, train_test_split
from sklearn.pipeline import Pipeline
from sklearn.preprocessing import OneHotEncoder
from sklearn.utils.validation import check_is_fitted

warnings.filterwarnings("ignore")

RANDOM_STATE = 42
CURRENT_DIR = os.path.dirname(os.path.abspath(__file__))
DATA_PATH = os.path.join(CURRENT_DIR, "dataset_panen.csv")
MODEL_PATH = os.path.join(CURRENT_DIR, "model_panen.pkl")

print("Versi Scikit-learn:", sklearn.__version__)
print(f"Membaca dataset dari: {DATA_PATH}...")
df = pd.read_csv(DATA_PATH)

# 1. Validasi struktur & kategori dataset (sesuai Tahap 3 .ipynb)
expected_columns = [
    "umur_tanaman_hari", "jumlah_tanaman", "nilai_ppm", "nilai_ph", "suhu",
    "kondisi_tanaman", "kondisi_instalasi", "kondisi_cuaca", "sisa_hari_panen",
]
numeric_columns = [
    "umur_tanaman_hari", "jumlah_tanaman", "nilai_ppm",
    "nilai_ph", "suhu", "sisa_hari_panen",
]
valid_categories = {
    "kondisi_tanaman": ["sehat", "pertumbuhan_lambat", "daun_menguning", "layu", "kutilang"],
    "kondisi_instalasi": ["normal", "terganggu", "rusak"],
    "kondisi_cuaca": ["cerah", "berawan", "mendung", "hujan"],
}

missing_columns = [c for c in expected_columns if c not in df.columns]
extra_columns = [c for c in df.columns if c not in expected_columns]
assert len(missing_columns) == 0, f"Kolom berikut belum tersedia: {missing_columns}"
assert len(extra_columns) == 0, f"Terdapat kolom tambahan: {extra_columns}"
for col in numeric_columns:
    assert pd.api.types.is_numeric_dtype(df[col]), f"Kolom {col} harus bertipe numerik."
    assert np.isfinite(df[col].dropna()).all(), f"Kolom {col} memiliki nilai tak hingga."
assert df["sisa_hari_panen"].notna().all(), "Target memiliki missing value."
assert (df["sisa_hari_panen"] > 0).all(), "Target harus bernilai positif."
for col, allowed in valid_categories.items():
    invalid = set(df[col].dropna().unique()) - set(allowed)
    assert len(invalid) == 0, f"Kategori tidak valid pada {col}: {invalid}"
assert len(df) > 0, "Dataset kosong."

# 2. Penentuan fitur dan target (sesuai Tahap 5 .ipynb)
feature_columns = [
    "umur_tanaman_hari", "jumlah_tanaman", "nilai_ppm", "nilai_ph", "suhu",
    "kondisi_tanaman", "kondisi_instalasi", "kondisi_cuaca",
]
target_column = "sisa_hari_panen"

X = df[feature_columns].copy()
y = df[target_column].copy()

# 3. Preprocessing (sesuai Tahap 6 .ipynb)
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

# 4. Pembagian data latih dan uji 80:20 (sesuai Tahap 7 .ipynb)
X_train, X_test, y_train, y_test = train_test_split(
    X, y, test_size=0.20, random_state=RANDOM_STATE
)
print(f"Total dataset: {len(X)} | Data latih: {len(X_train)} | Data uji: {len(X_test)}")

# 5. Hyperparameter tuning dengan RandomizedSearchCV 5-Fold CV (sesuai Tahap 10 .ipynb)
cv = KFold(n_splits=5, shuffle=True, random_state=RANDOM_STATE)

gb_pipeline = Pipeline([
    ("preprocessor", preprocessor),
    ("model", GradientBoostingRegressor(random_state=RANDOM_STATE)),
])

param_distributions = {
    "model__n_estimators": randint(100, 601),
    "model__learning_rate": loguniform(0.01, 0.2),
    "model__max_depth": randint(2, 6),
    "model__subsample": uniform(0.6, 0.4),
    "model__min_samples_split": randint(2, 21),
    "model__min_samples_leaf": randint(1, 11),
    "model__max_features": [None, "sqrt", 0.8],
    "model__loss": ["squared_error", "huber", "absolute_error"],
}

print("Melatih & melakukan hyperparameter tuning (40 iterasi, 5-fold CV)...")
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

# 6. Model final & evaluasi (sesuai Tahap 11 & 12 .ipynb)
final_model = search.best_estimator_
check_is_fitted(final_model.named_steps["model"])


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


baseline_pipeline = Pipeline([
    ("preprocessor", preprocessor),
    ("model", DummyRegressor(strategy="median")),
])
baseline_pipeline.fit(X_train, y_train)

evaluation_df = pd.DataFrame([
    {"Model": "Gradient Boosting - Data Latih", **evaluate(final_model, X_train, y_train)},
    {"Model": "Gradient Boosting - Data Uji", **evaluate(final_model, X_test, y_test)},
    {"Model": "Dummy (baseline) - Data Uji", **evaluate(baseline_pipeline, X_test, y_test)},
])
print("\nHASIL EVALUASI:")
print(evaluation_df.round(4).to_string(index=False))

# 7. Simpan model final (sesuai Tahap 15 .ipynb)
joblib.dump(final_model, MODEL_PATH)
print(f"\n✅ SUKSES! Model final berhasil disimpan ke {MODEL_PATH}")
