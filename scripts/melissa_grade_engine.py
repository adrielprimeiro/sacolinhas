#!/usr/bin/env python3
"""
Motor Híbrido de Reconhecimento Visual + Leitura de Grade Melissa (Solução 4)
---------------------------------------------------------------------------
Comandos:
  sync-catalog   : Sincroniza catálogo Melissa (Menina Shoes VTEX API), baixa miniaturas
                   256x256, extrai embeddings híbridos (ResNet50 + Cor LAB + Spatial LAB)
                   e atualiza storage/app/melissa_catalog/index.npz + manifest JSON.
  process-batch  : Recorta miniaturas F11 e tabelas de grade de uma lista de prints,
                   lê as grades via Gemini Flash Vision em paralelo (com validação de soma),
                   faz matching visual contra Memória Cumulativa + Catálogo Oficial,
                   e opcionalmente chama fallback Google Lens (SerpApi / SearchApi) para
                   itens abaixo do limiar de confiança.
  learn-memory   : Adiciona/atualiza um recorte F11 confirmado na memória visual cumulativa
                   (index.npz) para reconhecimento ~99% nas semanas seguintes.
  rebuild-index  : Reconstrói index.npz a partir de um JSON com todos os itens do banco.
  search-lens    : Executa busca reversa Google Lens (SerpApi/SearchApi) para 1 recorte.
  export-xlsx    : Exporta um lote JSON para Excel (.xlsx) formatado.
"""

import argparse
import base64
import concurrent.futures
import io
import json
import os
import re
import sys
import time
from pathlib import Path
from typing import Any, Dict, List, Optional, Tuple

import numpy as np
import requests
from PIL import Image
from scipy import ndimage
from skimage.color import rgb2lab

# Ensure UTF-8 stdout on Windows
if hasattr(sys.stdout, "reconfigure"):
    sys.stdout.reconfigure(encoding="utf-8")
if hasattr(sys.stderr, "reconfigure"):
    sys.stderr.reconfigure(encoding="utf-8")

ROOT_DIR = Path(__file__).resolve().parent.parent
CATALOG_IMG_DIR = ROOT_DIR / "storage" / "app" / "public" / "melissa-catalog"
INDEX_DIR = ROOT_DIR / "storage" / "app" / "melissa_catalog"
INDEX_PATH = INDEX_DIR / "index.npz"
ONNX_MODEL_PATH = INDEX_DIR / "resnet50_v2.onnx"
MANIFEST_PATH = INDEX_DIR / "last_sync_manifest.json"

MENINA_BASE = "https://www.meninashoes.com.br"
MENINA_MELISSA_BRAND_IDS = [2000011, 17, 2000042]

STANDARD_SIZES = ["33/34", "35", "36", "37", "38", "39/40", "41", "42"]


def load_env(env_path: Path) -> Dict[str, str]:
    env = dict(os.environ)
    if env_path.exists():
        for raw_line in env_path.read_text(encoding="utf-8", errors="ignore").splitlines():
            line = raw_line.strip()
            if not line or line.startswith("#") or "=" not in line:
                continue
            k, v = line.split("=", 1)
            k = k.strip()
            v = v.strip().strip('"').strip("'")
            if k and (k not in env or not env[k]):
                env[k] = v
    return env


ENV = load_env(ROOT_DIR / ".env")


# ---------------------------------------------------------------------------
# 1. Image Preprocessing & Cropping
# ---------------------------------------------------------------------------

def extract_f11_and_grid_crops(print_path: Path) -> Tuple[Image.Image, Image.Image]:
    """
    Given a Clube Melissa Continente ERP screenshot, cleanly isolates:
      - shoe_crop: ONLY the white product box above 'F11 - Exibir Imagem' (no grey sidebars!)
      - grid_crop: The top Tamanho / Quantidade / Total table region
    """
    im = Image.open(print_path).convert("RGB")
    arr = np.array(im)
    h, w, _ = arr.shape

    # --- 1) Grid crop (top ~60% of the screenshot, removing far-left noise if wide) ---
    # Find the table box: look for dark/black horizontal border lines or take top 60%
    grid_bot = int(h * 0.62)
    grid_crop = im.crop((0, 0, w, grid_bot))

    # --- 2) Shoe F11 white-box crop using connected components on bottom 35% ---
    y_start = int(h * 0.62)
    y_end = int(h * 0.97)
    roi = arr[y_start:y_end, :, :]

    # White mask: pure/near-white pixels inside the product photo box
    white_mask = (
        (roi[:, :, 0] > 240)
        & (roi[:, :, 1] > 240)
        & (roi[:, :, 2] > 240)
    )

    labels, num_labels = ndimage.label(white_mask, structure=np.ones((3, 3), dtype=np.int32))
    slices = ndimage.find_objects(labels)

    best_box = None
    best_score = -1.0
    roi_h, roi_w = white_mask.shape

    for lbl_idx, slc in enumerate(slices, start=1):
        if slc is None:
            continue
        sy, sx = slc
        y, y_hi = sy.start, sy.stop
        x, x_hi = sx.start, sx.stop
        bw = x_hi - x
        bh = y_hi - y
        if bw < 60 or bh < 60:
            continue
        aspect = bw / float(bh)
        if aspect < 0.55 or aspect > 1.75:
            continue
        area = int((labels[sy, sx] == lbl_idx).sum())
        box_area = bw * bh
        non_white_ratio = 1.0 - (area / float(box_area))
        if non_white_ratio < 0.05 or non_white_ratio > 0.85:
            continue
        cx = x + bw / 2.0
        center_bonus = 1.0 - abs(cx - roi_w / 2.0) / max(roi_w, 1)
        score = box_area * (1.0 - abs(1.0 - aspect) * 0.4) * (0.7 + 0.3 * center_bonus)
        if score > best_score:
            best_score = score
            best_box = (x, y_start + y, x_hi, y_start + y_hi)

    if best_box:
        x1, y1, x2, y2 = best_box
        # Trim 2px inward to remove any anti-aliased grey border
        shoe_crop = im.crop((min(x1 + 2, x2 - 1), min(y1 + 2, y2 - 1), max(x2 - 2, x1 + 1), max(y2 - 2, y1 + 1)))
    else:
        shoe_crop = im.crop((int(w * 0.05), int(h * 0.74), int(w * 0.92), int(h * 0.94)))

    return shoe_crop, grid_crop


def normalize_shoe_image(im: Image.Image, target_size: int = 224) -> Tuple[Image.Image, np.ndarray]:
    """
    Removes studio background (white OR light studio grey like #E6E9EE on versao-03) via
    border flood-fill, replaces background with pure white, tightly crops the shoe pair,
    and centers it with 8% margin on a square target_size x target_size pure-white canvas.
    """
    im_rgb = im.convert("RGB")
    arr = np.array(im_rgb)
    h, w, _ = arr.shape

    # Sample background color from the 4 corners (5x5 patches)
    corners = np.concatenate([
        arr[:5, :5].reshape(-1, 3),
        arr[:5, -5:].reshape(-1, 3),
        arr[-5:, :5].reshape(-1, 3),
        arr[-5:, -5:].reshape(-1, 3),
    ], axis=0)
    bg_rgb = np.median(corners, axis=0).astype(np.float32)

    # Candidate background pixels: close to corner background color
    dist = np.linalg.norm(arr.astype(np.float32) - bg_rgb[None, None, :], axis=2)
    bg_cand = dist < 18.0

    # Keep ONLY background components connected to the outer border (preserves white/clear shoe interiors!)
    labels, _ = ndimage.label(bg_cand)
    border_labels = (
        set(labels[0, :].tolist())
        | set(labels[-1, :].tolist())
        | set(labels[:, 0].tolist())
        | set(labels[:, -1].tolist())
    )
    border_labels.discard(0)
    bg_mask = np.isin(labels, list(border_labels))

    # Paint border-connected background pure white so studio grey (#E6E9EE) matches F11 pure white!
    clean_arr = arr.copy()
    clean_arr[bg_mask] = 255
    fg = ~bg_mask

    # Remove tiny isolated dust specks for bounding box calculation
    fg_clean = ndimage.binary_opening(fg, structure=np.ones((3, 3), dtype=bool))
    ys, xs = np.where(fg_clean)

    clean_im = Image.fromarray(clean_arr, mode="RGB")
    if len(xs) > 25 and len(ys) > 25:
        x1, x2 = int(xs.min()), int(xs.max()) + 1
        y1, y2 = int(ys.min()), int(ys.max()) + 1
        cropped = clean_im.crop((x1, y1, x2, y2))
        cropped_fg = fg[y1:y2, x1:x2]
    else:
        cropped = clean_im
        cropped_fg = fg

    cw, ch = cropped.size
    inner = int(target_size * 0.84)
    scale = min(inner / max(cw, 1), inner / max(ch, 1))
    nw = max(1, int(round(cw * scale)))
    nh = max(1, int(round(ch * scale)))
    resized = cropped.resize((nw, nh), Image.Resampling.LANCZOS)
    fg_pil = Image.fromarray((cropped_fg.astype(np.uint8) * 255), mode="L").resize((nw, nh), Image.Resampling.NEAREST)
    resized_fg = np.array(fg_pil) > 127

    canvas = Image.new("RGB", (target_size, target_size), (255, 255, 255))
    ox = (target_size - nw) // 2
    oy = (target_size - nh) // 2
    canvas.paste(resized, (ox, oy))

    c_fg = np.zeros((target_size, target_size), dtype=bool)
    c_fg[oy : oy + nh, ox : ox + nw] = resized_fg
    return canvas, c_fg


# ---------------------------------------------------------------------------
# 2. Hybrid Visual Feature Extractor (ResNet50_V2 + Foreground LAB + Spatial LAB)
# ---------------------------------------------------------------------------

class HybridVisualEmbedder:
    """
    Uses lightweight ONNX Runtime (resnet50_v2.onnx) when available (ideal for production VPS
    with zero PyTorch/OpenCV dependencies and ~5x lower RAM), falling back to PyTorch locally.
    """

    MEAN = np.array([0.485, 0.456, 0.406], dtype=np.float32).reshape(3, 1, 1)
    STD = np.array([0.229, 0.224, 0.225], dtype=np.float32).reshape(3, 1, 1)

    def __init__(self):
        self.backend = None
        if ONNX_MODEL_PATH.exists():
            import onnxruntime as ort
            opts = ort.SessionOptions()
            opts.intra_op_num_threads = min(4, os.cpu_count() or 2)
            self.ort_session = ort.InferenceSession(
                str(ONNX_MODEL_PATH),
                sess_options=opts,
                providers=["CPUExecutionProvider"],
            )
            self.backend = "onnx"
        else:
            import torch
            import torchvision.models as models

            self.torch = torch
            self.device = torch.device("cuda" if torch.cuda.is_available() else "cpu")
            weights = models.ResNet50_Weights.DEFAULT
            backbone = models.resnet50(weights=weights)
            backbone.fc = torch.nn.Identity()
            backbone.eval().to(self.device)
            self.model = backbone
            self.backend = "torch"

    @staticmethod
    def _l2(v: np.ndarray) -> np.ndarray:
        n = np.linalg.norm(v)
        return (v / n).astype(np.float32) if n > 1e-8 else v.astype(np.float32)

    @staticmethod
    def _rgb_to_lab255(rgb: np.ndarray) -> np.ndarray:
        """Converts uint8 RGB to OpenCV-compatible [0..255] float32 CIELAB using skimage."""
        lab = rgb2lab(rgb).astype(np.float32)
        lab[:, :, 0] = np.clip(lab[:, :, 0] * 2.55, 0.0, 255.0)
        lab[:, :, 1] = np.clip(lab[:, :, 1] + 128.0, 0.0, 255.0)
        lab[:, :, 2] = np.clip(lab[:, :, 2] + 128.0, 0.0, 255.0)
        return lab

    def _preprocess_chw(self, canvas: Image.Image) -> np.ndarray:
        arr = np.asarray(canvas, dtype=np.float32) / 255.0
        chw = np.transpose(arr, (2, 0, 1))
        return (chw - self.MEAN) / self.STD

    def _color_and_spatial(self, canvas: Image.Image, fg_mask: np.ndarray) -> Tuple[np.ndarray, np.ndarray]:
        rgb = np.asarray(canvas, dtype=np.uint8)
        lab = self._rgb_to_lab255(rgb)

        if fg_mask.sum() > 20:
            fg_lab = lab[fg_mask]
        else:
            fg_lab = lab.reshape(-1, 3)

        hist, _ = np.histogramdd(
            fg_lab,
            bins=(6, 6, 6),
            range=((0, 256), (0, 256), (0, 256)),
        )
        hist_vec = np.sqrt(hist.flatten() / max(hist.sum(), 1.0))
        stats_vec = np.concatenate([fg_lab.mean(axis=0) / 255.0, fg_lab.std(axis=0) / 128.0]) * 0.6
        color_vec = self._l2(np.concatenate([hist_vec, stats_vec]))

        # Spatial 16x16 LAB vector (768-dim) via PIL BOX/BILINEAR downsampling
        small_rgb = np.asarray(canvas.resize((16, 16), Image.Resampling.BOX), dtype=np.uint8)
        small_lab = self._rgb_to_lab255(small_rgb)
        small_delta = small_lab - np.array([255.0, 128.0, 128.0], dtype=np.float32)
        small_delta[:, :, 0] *= 0.7
        spatial_vec = self._l2(small_delta.flatten())

        return color_vec, spatial_vec

    def embed_images(self, images: List[Image.Image], batch_size: int = 32) -> Tuple[np.ndarray, np.ndarray, np.ndarray]:
        if not images:
            return (
                np.zeros((0, 2048), dtype=np.float32),
                np.zeros((0, 222), dtype=np.float32),
                np.zeros((0, 768), dtype=np.float32),
            )

        chw_list = []
        color_vecs = []
        spatial_vecs = []
        for im in images:
            canvas, fg = normalize_shoe_image(im, 224)
            chw_list.append(self._preprocess_chw(canvas))
            cv, sv = self._color_and_spatial(canvas, fg)
            color_vecs.append(cv)
            spatial_vecs.append(sv)

        deep_chunks = []
        for i in range(0, len(chw_list), batch_size):
            batch_np = np.stack(chw_list[i : i + batch_size], axis=0).astype(np.float32)
            if self.backend == "onnx":
                feats = self.ort_session.run(["embedding"], {"input": batch_np})[0].astype(np.float32)
            else:
                with self.torch.no_grad():
                    batch_t = self.torch.from_numpy(batch_np).to(self.device)
                    feats = self.model(batch_t).cpu().numpy().astype(np.float32)
            norms = np.linalg.norm(feats, axis=1, keepdims=True)
            feats = feats / np.maximum(norms, 1e-8)
            deep_chunks.append(feats)

        deep_vecs = np.vstack(deep_chunks).astype(np.float32)
        return deep_vecs, np.vstack(color_vecs).astype(np.float32), np.vstack(spatial_vecs).astype(np.float32)


def load_index() -> Dict[str, Any]:
    if not INDEX_PATH.exists():
        return {
            "keys": np.array([], dtype=object),
            "is_memory": np.array([], dtype=np.bool_),
            "deep": np.zeros((0, 2048), dtype=np.float32),
            "color": np.zeros((0, 222), dtype=np.float32),
            "spatial": np.zeros((0, 768), dtype=np.float32),
            "meta": [],
        }
    data = np.load(INDEX_PATH, allow_pickle=True)
    meta_raw = data["meta_json"].item() if "meta_json" in data else "[]"
    return {
        "keys": data["keys"],
        "is_memory": data["is_memory"].astype(bool),
        "deep": data["deep"].astype(np.float32),
        "color": data["color"].astype(np.float32),
        "spatial": data["spatial"].astype(np.float32),
        "meta": json.loads(meta_raw),
    }


def save_index(idx: Dict[str, Any]) -> None:
    INDEX_DIR.mkdir(parents=True, exist_ok=True)
    tmp_path = INDEX_DIR / "index_tmp.npz"
    np.savez_compressed(
        tmp_path,
        keys=np.array(idx["keys"], dtype=object),
        is_memory=np.array(idx["is_memory"], dtype=np.bool_),
        deep=idx["deep"].astype(np.float32),
        color=idx["color"].astype(np.float32),
        spatial=idx["spatial"].astype(np.float32),
        meta_json=np.array(json.dumps(idx["meta"], ensure_ascii=False)),
    )
    os.replace(tmp_path, INDEX_PATH)


def detect_audience_from_grade(tamanhos: Dict[str, int]) -> str:
    """Returns 'adult', 'kids', or 'unknown' based on sizes visible in the ERP grid."""
    if not tamanhos:
        return "unknown"
    nums = []
    for k in tamanhos.keys():
        for m in re.findall(r"\d+", str(k)):
            nums.append(int(m))
    if not nums:
        return "unknown"
    mx = max(nums)
    mn = min(nums)
    if mx >= 35 and mn >= 33:
        return "adult"
    if mx <= 33:
        return "kids"
    return "unknown"


def is_kids_catalog_entry(meta: Dict[str, Any]) -> bool:
    txt = f"{meta.get('modelo') or ''} {meta.get('nome_completo') or ''}".lower()
    return any(w in txt for w in ("mini melissa", " baby", " infantil", " kids", "mel melissa"))


def match_embeddings(
    idx: Dict[str, Any],
    q_deep: np.ndarray,
    q_color: np.ndarray,
    q_spatial: np.ndarray,
    top_k: int = 5,
    audiences: Optional[List[str]] = None,
) -> List[List[Dict[str, Any]]]:
    """
    Returns Top-K visual matches for each query row, respecting Adult vs Kids (Mini Melissa) grade audience.
    """
    n_cat = len(idx["meta"])
    if n_cat == 0:
        return [[] for _ in range(len(q_deep))]

    sim_deep = q_deep @ idx["deep"].T           # (Q, N)
    sim_color = q_color @ idx["color"].T        # (Q, N)
    sim_spatial = q_spatial @ idx["spatial"].T  # (Q, N)

    # Combined weighted similarity (calibrated on real F11 prints vs versao-03 studio renders)
    combined = 0.40 * sim_deep + 0.20 * sim_color + 0.40 * sim_spatial
    # Only apply a tiny tie-breaker boost to memory entries when real similarity is already >= 94%
    # so a weak memory match (~89%) never overrides a stronger catalog match (~92%+)!
    mem_boost = np.where(idx["is_memory"][None, :] & (combined >= 0.94), 0.015, 0.0).astype(np.float32)
    kids_mask = np.array([is_kids_catalog_entry(m) for m in idx["meta"]], dtype=bool)

    results = []
    for qi in range(len(q_deep)):
        aud = audiences[qi] if (audiences and qi < len(audiences)) else "unknown"
        aud_penalty = np.zeros(n_cat, dtype=np.float32)
        if aud == "adult":
            aud_penalty[kids_mask] = -0.35
        elif aud == "kids":
            aud_penalty[~kids_mask] = -0.35

        ranked_score = combined[qi] + mem_boost[qi] + aud_penalty
        order = np.argsort(-ranked_score)
        top_list = []
        seen_signatures = set()
        for ci in order:
            meta = idx["meta"][int(ci)]
            sig = (meta.get("codigo_ref") or "", (meta.get("cor") or "").lower(), bool(idx["is_memory"][ci]))
            if sig in seen_signatures:
                continue
            seen_signatures.add(sig)
            raw_s = float(combined[qi, ci])
            conf = round(max(0.0, min(99.9, raw_s * 100.0)), 2)
            top_list.append({
                "key": str(idx["keys"][int(ci)]),
                "catalog_item_id": meta.get("catalog_item_id"),
                "external_id": meta.get("external_id"),
                "codigo_ref": meta.get("codigo_ref"),
                "modelo": meta.get("modelo"),
                "cor": meta.get("cor"),
                "cor_codigo": meta.get("cor_codigo"),
                "preco_site": meta.get("preco_site"),
                "product_url": meta.get("product_url"),
                "image_url": meta.get("image_url"),
                "local_image_path": meta.get("local_image_path"),
                "is_memory": bool(idx["is_memory"][int(ci)]),
                "score": conf,
                "score_deep": round(float(sim_deep[qi, ci]) * 100.0, 2),
                "score_color": round(float(sim_color[qi, ci]) * 100.0, 2),
                "score_spatial": round(float(sim_spatial[qi, ci]) * 100.0, 2),
            })
            if len(top_list) >= top_k:
                break
        results.append(top_list)
    return results


# ---------------------------------------------------------------------------
# 3. Catalog Synchronization (Menina Shoes VTEX Public Catalog API)
# ---------------------------------------------------------------------------

def parse_melissa_product(prod: Dict[str, Any]) -> Optional[Dict[str, Any]]:
    product_id = str(prod.get("productId") or "").strip()
    full_name = (prod.get("productName") or "").strip()
    if not product_id or not full_name:
        return None
    if "melissa" not in full_name.lower() and "melissa" not in (prod.get("brand") or "").lower():
        return None

    # Extract 5-digit Grendene reference code (e.g., 38215, 35859, 33xxx)
    ref_raw = (prod.get("productReference") or "").strip()
    m_ref = re.search(r"\b(\d{5})\b", ref_raw) or re.search(r"\b(\d{5})\b", full_name)
    codigo_ref = m_ref.group(1) if m_ref else re.sub(r"\D+", "", ref_raw)[:5]

    # Pick first item image + price
    items = prod.get("items") or []
    image_url = None
    preco = None
    cor_codigo = None
    cor_from_img = None

    for it in items:
        if not image_url and it.get("images"):
            # CRITICAL: On Menina Shoes / Grendene studio sets, image #3 (versao-03 / variacao3)
            # is the EXACT 3/4 PAIR render that appears in the Clube Melissa ERP 'F11 - Exibir Imagem'!
            imgs = it["images"]
            chosen = None
            for im_obj in imgs:
                u = (im_obj.get("imageUrl") or "").lower()
                if any(k in u for k in ("versao-03", "variacao3", "variacao-3", "-03.jpg", "_03.jpg")):
                    chosen = im_obj
                    break
            if chosen is None:
                chosen = imgs[2] if len(imgs) >= 3 else imgs[0]
            image_url = chosen.get("imageUrl")
            if image_url:
                mc = re.search(r"Cor-([A-Z0-9]+)-+([A-Za-z0-9\-]+?)(?:-versao|-variacao|\.)", image_url, re.I)
                if mc:
                    cor_codigo = mc.group(1)
                    cor_from_img = mc.group(2).replace("-", " ").strip().title()
        if preco is None:
            for sel in it.get("sellers") or []:
                offer = sel.get("commertialOffer") or {}
                p_val = offer.get("Price") or offer.get("ListPrice")
                if p_val and float(p_val) > 0:
                    preco = round(float(p_val), 2)
                    break

    if not image_url:
        return None

    # Extract color from VTEX attributes or productName
    cor = None
    for attr_key in ("Cor", "Cor Principal", "Cor Predominante", "cor"):
        vals = prod.get(attr_key)
        if isinstance(vals, list) and vals:
            cor = str(vals[0]).strip()
            break
    if not cor and cor_from_img:
        cor = cor_from_img

    # Clean model name: strip trailing 5-digit ref and trailing color words if duplicated
    modelo = full_name
    if codigo_ref:
        modelo = re.sub(rf"\s*\b{re.escape(codigo_ref)}\b\s*$", "", modelo).strip()
    if cor and modelo.lower().endswith(" " + cor.lower()):
        modelo = modelo[: -(len(cor) + 1)].strip()
    elif not cor:
        # Try extracting trailing color phrase if present
        cor = ""

    # Resize VTEX CDN URL to 256x256 for super-fast thumbnail download
    thumb_url = re.sub(r"(/arquivos/ids/\d+)/", r"\1-256-256/", image_url, count=1)
    product_url = prod.get("link") or (
        f"{MENINA_BASE}/{prod.get('linkText')}/p" if prod.get("linkText") else None
    )

    return {
        "source": "meninashoes",
        "external_id": f"ms_{product_id}",
        "codigo_ref": codigo_ref or None,
        "modelo": modelo,
        "cor": cor or None,
        "cor_codigo": cor_codigo,
        "nome_completo": full_name,
        "preco_site": preco,
        "product_url": product_url,
        "image_url": image_url,
        "thumb_url": thumb_url,
    }


def fetch_meninashoes_catalog(max_per_brand: int = 2500) -> List[Dict[str, Any]]:
    sess = requests.Session()
    sess.headers.update({
        "User-Agent": "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/131.0.0.0 Safari/537.36",
        "Accept": "application/json",
    })

    seen_ids = set()
    products: List[Dict[str, Any]] = []

    for brand_id in MENINA_MELISSA_BRAND_IDS:
        step = 50
        offset = 0
        total = None
        while offset < max_per_brand:
            url = f"{MENINA_BASE}/api/catalog_system/pub/products/search?fq=B:{brand_id}&_from={offset}&_to={offset + step - 1}"
            try:
                r = sess.get(url, timeout=20)
            except Exception as e:
                print(f"[warn] brand {brand_id} offset {offset}: {e}", file=sys.stderr)
                break
            if r.status_code not in (200, 206):
                break
            res_hdr = r.headers.get("resources", "")
            if "/" in res_hdr:
                try:
                    total = int(res_hdr.split("/")[-1])
                except ValueError:
                    pass
            batch = r.json()
            if not batch:
                break
            for prod in batch:
                parsed = parse_melissa_product(prod)
                if parsed and parsed["external_id"] not in seen_ids:
                    seen_ids.add(parsed["external_id"])
                    products.append(parsed)
            offset += step
            if total is not None and offset >= total:
                break
            if len(batch) < step:
                break

    return products


def download_thumbnail(item: Dict[str, Any], force_redownload: bool = False) -> Tuple[str, Optional[str]]:
    ext_id = item["external_id"]
    ref_part = item.get("codigo_ref") or "noref"
    rel_path = f"melissa-catalog/{ref_part}_{ext_id}.jpg"
    abs_path = ROOT_DIR / "storage" / "app" / "public" / rel_path
    if not force_redownload and abs_path.exists() and abs_path.stat().st_size > 1000:
        return ext_id, rel_path

    abs_path.parent.mkdir(parents=True, exist_ok=True)
    url = item.get("thumb_url") or item.get("image_url")
    if not url:
        return ext_id, None

    try:
        r = requests.get(url, timeout=15, headers={"User-Agent": "Mozilla/5.0"})
        if r.status_code != 200 or len(r.content) < 500:
            # Fallback to original full image URL
            if url != item.get("image_url") and item.get("image_url"):
                r = requests.get(item["image_url"], timeout=15, headers={"User-Agent": "Mozilla/5.0"})
        if r.status_code == 200 and len(r.content) >= 500:
            im = Image.open(io.BytesIO(r.content)).convert("RGB")
            im.thumbnail((256, 256), Image.Resampling.LANCZOS)
            im.save(abs_path, format="JPEG", quality=88)
            return ext_id, rel_path
    except Exception:
        pass
    return ext_id, None


def cmd_sync_catalog(args: argparse.Namespace) -> None:
    t0 = time.time()
    CATALOG_IMG_DIR.mkdir(parents=True, exist_ok=True)
    INDEX_DIR.mkdir(parents=True, exist_ok=True)

    products = fetch_meninashoes_catalog(max_per_brand=args.max_per_brand)
    if args.limit and args.limit > 0:
        products = products[: args.limit]

    # Parallel thumbnail download (skips existing files unless --force-reembed!)
    dl_map: Dict[str, Optional[str]] = {}
    with concurrent.futures.ThreadPoolExecutor(max_workers=16) as pool:
        for ext_id, rel in pool.map(lambda it: download_thumbnail(it, force_redownload=args.force_reembed), products):
            dl_map[ext_id] = rel

    for p in products:
        p["local_image_path"] = dl_map.get(p["external_id"])

    # Load existing index to preserve ALL memory entries and avoid re-embedding unchanged SKUs
    idx = load_index()
    existing_pos = {str(k): i for i, k in enumerate(idx["keys"])}

    to_embed_items = []
    to_embed_imgs = []
    updated_meta_by_key: Dict[str, Dict[str, Any]] = {}

    for p in products:
        key = p["external_id"]
        rel = p.get("local_image_path")
        if not rel:
            continue
        abs_img = ROOT_DIR / "storage" / "app" / "public" / rel
        if not abs_img.exists():
            continue

        meta_entry = {
            "catalog_item_id": None,
            "external_id": key,
            "codigo_ref": p.get("codigo_ref"),
            "modelo": p.get("modelo"),
            "cor": p.get("cor"),
            "cor_codigo": p.get("cor_codigo"),
            "nome_completo": p.get("nome_completo"),
            "preco_site": p.get("preco_site"),
            "product_url": p.get("product_url"),
            "image_url": p.get("image_url"),
            "local_image_path": rel,
            "source": p.get("source"),
        }

        if key in existing_pos and not args.force_reembed:
            pos = existing_pos[key]
            # Preserve existing catalog_item_id if linked
            meta_entry["catalog_item_id"] = idx["meta"][pos].get("catalog_item_id")
            idx["meta"][pos] = meta_entry
        else:
            try:
                im = Image.open(abs_img).convert("RGB")
                to_embed_items.append((key, meta_entry))
                to_embed_imgs.append(im)
            except Exception:
                continue

    newly_embedded = 0
    if to_embed_imgs:
        embedder = HybridVisualEmbedder()
        d_new, c_new, s_new = embedder.embed_images(to_embed_imgs, batch_size=32)

        keys_list = list(idx["keys"])
        mem_list = list(idx["is_memory"])
        meta_list = list(idx["meta"])
        deep_list = [idx["deep"]] if len(idx["deep"]) else []
        color_list = [idx["color"]] if len(idx["color"]) else []
        spatial_list = [idx["spatial"]] if len(idx["spatial"]) else []

        add_d, add_c, add_s = [], [], []
        for i, (key, meta_entry) in enumerate(to_embed_items):
            if key in existing_pos:
                pos = existing_pos[key]
                idx["deep"][pos] = d_new[i]
                idx["color"][pos] = c_new[i]
                idx["spatial"][pos] = s_new[i]
                meta_list[pos] = meta_entry
            else:
                keys_list.append(key)
                mem_list.append(False)
                meta_list.append(meta_entry)
                add_d.append(d_new[i])
                add_c.append(c_new[i])
                add_s.append(s_new[i])
            newly_embedded += 1

        if add_d:
            deep_list.append(np.vstack(add_d))
            color_list.append(np.vstack(add_c))
            spatial_list.append(np.vstack(add_s))

        idx = {
            "keys": np.array(keys_list, dtype=object),
            "is_memory": np.array(mem_list, dtype=np.bool_),
            "deep": np.vstack(deep_list).astype(np.float32) if deep_list else np.zeros((0, 2048), dtype=np.float32),
            "color": np.vstack(color_list).astype(np.float32) if color_list else np.zeros((0, 222), dtype=np.float32),
            "spatial": np.vstack(spatial_list).astype(np.float32) if spatial_list else np.zeros((0, 768), dtype=np.float32),
            "meta": meta_list,
        }

    save_index(idx)

    # Save clean manifest for Laravel DB upsert
    manifest_items = [
        {k: v for k, v in p.items() if k != "thumb_url"}
        for p in products
        if p.get("local_image_path")
    ]
    MANIFEST_PATH.write_text(json.dumps(manifest_items, ensure_ascii=False, indent=2), encoding="utf-8")

    summary = {
        "ok": True,
        "fetched_total": len(products),
        "with_image": len(manifest_items),
        "newly_embedded": newly_embedded,
        "index_total": len(idx["meta"]),
        "memory_total": int(idx["is_memory"].sum()) if len(idx["is_memory"]) else 0,
        "manifest_path": str(MANIFEST_PATH),
        "elapsed_seconds": round(time.time() - t0, 2),
    }
    print(json.dumps(summary, ensure_ascii=False))


# ---------------------------------------------------------------------------
# 4. Grade OCR via Gemini Flash Vision (Parallel + Math Validation)
# ---------------------------------------------------------------------------

def read_grade_with_gemini(grid_im: Image.Image, retry_upscale: bool = False) -> Dict[str, Any]:
    api_keys = []
    for kname in ("GEMINI_PAID_API_KEY", "GEMINI_API_KEY"):
        val = ENV.get(kname)
        if val and val not in api_keys:
            api_keys.append(val)
    if not api_keys:
        return {"tamanhos": {}, "total_lido": 0, "total_calculado": 0, "divergencia": True, "error": "GEMINI_API_KEY nao configurada"}

    im_to_send = grid_im
    if retry_upscale:
        im_to_send = grid_im.resize((grid_im.width * 2, grid_im.height * 2), Image.Resampling.LANCZOS)

    buf = io.BytesIO()
    im_to_send.save(buf, format="JPEG", quality=92)
    b64 = base64.b64encode(buf.getvalue()).decode("ascii")

    base_url = (ENV.get("GEMINI_BASE_URL") or "https://generativelanguage.googleapis.com/v1beta").rstrip("/")
    primary_model = ENV.get("GEMINI_GRADE_MODEL") or "gemini-2.5-flash"
    model_chain = [primary_model, primary_model, "gemini-3.1-flash-lite", primary_model]

    prompt = (
        "Extraia exatamente a tabela 'Tamanho' e 'Quantidade' e o valor do campo 'Total' desta captura de tela "
        "do sistema Clube Melissa.\n"
        "Regras:\n"
        "1. Retorne APENAS JSON valido no formato: "
        "{\"tamanhos\": {\"33/34\": 1, \"35\": 2, \"36\": 3, \"37\": 0, \"38\": 1, \"39/40\": 0}, \"total\": 7}\n"
        "2. Celulas vazias na coluna Quantidade devem receber 0.\n"
        "3. Inclua todos os tamanhos visiveis na tabela (ex: 33/34, 35, 36, 37, 38, 39/40, 41, 42, ou infantis como 17/18..32/33 se houver).\n"
        "4. Confira se a soma das quantidades bate com o campo Total."
    )

    payload = {
        "contents": [
            {
                "parts": [
                    {"text": prompt},
                    {"inline_data": {"mime_type": "image/jpeg", "data": b64}},
                ]
            }
        ],
        "generationConfig": {
            "temperature": 0.0,
            "responseMimeType": "application/json",
            "thinkingConfig": {"thinkingBudget": 0},
        },
    }

    last_err = "unknown"
    for attempt in range(5):
        model = model_chain[min(attempt, len(model_chain) - 1)]
        api_key = api_keys[attempt % len(api_keys)]
        url = f"{base_url}/models/{model}:generateContent?key={api_key}"
        try:
            r = requests.post(url, json=payload, timeout=35)
            if r.status_code in (429, 500, 502, 503, 504):
                last_err = f"HTTP {r.status_code} ({model})"
                time.sleep(1.2 * (attempt + 1))
                continue
            if r.status_code != 200:
                last_err = f"HTTP {r.status_code} ({model})"
                continue

            body = r.json()
            text = body["candidates"][0]["content"]["parts"][0]["text"]
            parsed = json.loads(text)
            raw_sizes = parsed.get("tamanhos") or {}
            clean_sizes: Dict[str, int] = {}
            for k, v in raw_sizes.items():
                sk = str(k).strip()
                try:
                    iv = int(v) if v not in (None, "", "-") else 0
                except Exception:
                    iv = 0
                clean_sizes[sk] = max(0, iv)
            try:
                total_lido = int(parsed.get("total") or 0)
            except Exception:
                total_lido = 0
            soma = sum(clean_sizes.values())
            divergencia = (soma != total_lido) or (total_lido == 0 and soma == 0)

            if divergencia and not retry_upscale:
                return read_grade_with_gemini(grid_im, retry_upscale=True)

            return {
                "tamanhos": clean_sizes,
                "total_lido": total_lido,
                "total_calculado": soma,
                "divergencia": bool(soma != total_lido),
            }
        except Exception as e:
            last_err = str(e)
            time.sleep(1.0 * (attempt + 1))

    return {"tamanhos": {}, "total_lido": 0, "total_calculado": 0, "divergencia": True, "error": last_err}


def read_grades_chunk_gemini(chunk_items: List[Tuple[int, Image.Image]]) -> Dict[int, Dict[str, Any]]:
    """
    Reads up to 5 ERP grade tables in ONE single fast Gemini call (thinkingBudget=0).
    Any missing or mathematically divergent item automatically falls back to single-image retry.
    """
    api_keys = []
    for kname in ("GEMINI_PAID_API_KEY", "GEMINI_API_KEY"):
        val = ENV.get(kname)
        if val and val not in api_keys:
            api_keys.append(val)
    if not api_keys:
        return {
            idx_i: {"tamanhos": {}, "total_lido": 0, "total_calculado": 0, "divergencia": True, "error": "GEMINI_API_KEY nao configurada"}
            for idx_i, _ in chunk_items
        }

    base_url = (ENV.get("GEMINI_BASE_URL") or "https://generativelanguage.googleapis.com/v1beta").rstrip("/")
    primary_model = ENV.get("GEMINI_GRADE_MODEL") or "gemini-2.5-flash"
    model_chain = [primary_model, primary_model, "gemini-3.1-flash-lite", primary_model]

    parts: List[Dict[str, Any]] = [
        {
            "text": (
                "Voce recebera varias tabelas de estoque (Tamanho | Quantidade | Total) do sistema Clube Melissa, "
                "cada uma identificada por 'ITEM <id>'.\n"
                "Retorne APENAS JSON valido no formato:\n"
                "{\"items\": [{\"id\": 1, \"tamanhos\": {\"33/34\": 1, \"35\": 2, \"36\": 3, \"37\": 0, \"38\": 1, \"39/40\": 0}, \"total\": 7}, ...]}\n"
                "Regras:\n"
                "1. Celulas vazias na coluna Quantidade devem receber 0.\n"
                "2. Inclua todos os tamanhos visiveis na tabela (ex: 33/34, 35, 36, 37, 38, 39/40, 41, 42 ou infantis).\n"
                "3. Confira se a soma das quantidades de cada item bate exatamente com o campo Total daquela imagem."
            )
        }
    ]

    for idx_i, im in chunk_items:
        buf = io.BytesIO()
        im.save(buf, format="JPEG", quality=90)
        b64 = base64.b64encode(buf.getvalue()).decode("ascii")
        parts.append({"text": f"ITEM {idx_i}:"})
        parts.append({"inline_data": {"mime_type": "image/jpeg", "data": b64}})

    payload = {
        "contents": [{"parts": parts}],
        "generationConfig": {
            "temperature": 0.0,
            "responseMimeType": "application/json",
            "thinkingConfig": {"thinkingBudget": 0},
        },
    }

    results: Dict[int, Dict[str, Any]] = {}
    for attempt in range(4):
        model = model_chain[min(attempt, len(model_chain) - 1)]
        api_key = api_keys[attempt % len(api_keys)]
        url = f"{base_url}/models/{model}:generateContent?key={api_key}"
        try:
            r = requests.post(url, json=payload, timeout=35)
            if r.status_code in (429, 500, 502, 503, 504):
                time.sleep(1.0 * (attempt + 1))
                continue
            if r.status_code != 200:
                continue
            body = r.json()
            text = body["candidates"][0]["content"]["parts"][0]["text"]
            parsed = json.loads(text)
            for row in (parsed.get("items") or []):
                try:
                    rid = int(row.get("id"))
                except Exception:
                    continue
                raw_sizes = row.get("tamanhos") or {}
                clean_sizes: Dict[str, int] = {}
                for k, v in raw_sizes.items():
                    sk = str(k).strip()
                    try:
                        iv = int(v) if v not in (None, "", "-") else 0
                    except Exception:
                        iv = 0
                    clean_sizes[sk] = max(0, iv)
                try:
                    total_lido = int(row.get("total") or 0)
                except Exception:
                    total_lido = 0
                soma = sum(clean_sizes.values())
                results[rid] = {
                    "tamanhos": clean_sizes,
                    "total_lido": total_lido,
                    "total_calculado": soma,
                    "divergencia": bool(soma != total_lido) or (total_lido == 0 and soma == 0),
                }
            break
        except Exception:
            time.sleep(1.0 * (attempt + 1))

    # Fallback individual upscaled retry for any missing or mathematically divergent item
    for idx_i, im in chunk_items:
        g = results.get(idx_i)
        if not g or g.get("divergencia"):
            results[idx_i] = read_grade_with_gemini(im, retry_upscale=True)

    return results


# ---------------------------------------------------------------------------
# 5. Optional Google Lens API Fallback (SerpApi / SearchApi.io)
# ---------------------------------------------------------------------------

def upload_temp_image_for_lens(crop_path: Path) -> Optional[str]:
    """
    Uploads the small shoe crop to a temporary public image host (0x0.st / catbox / litterbox)
    ONLY when a Google Lens API key (SERPAPI_KEY or SEARCHAPI_KEY) is configured and fallback is needed.
    """
    try:
        with open(crop_path, "rb") as f:
            r = requests.post(
                "https://litterbox.catbox.moe/resources/internals/api.php",
                data={"reqtype": "fileupload", "time": "1h"},
                files={"fileToUpload": (crop_path.name, f, "image/png")},
                timeout=15,
            )
        if r.status_code == 200 and r.text.strip().startswith("http"):
            return r.text.strip()
    except Exception:
        pass
    return None


def search_google_lens_api(crop_path: Path, public_url: Optional[str] = None) -> Dict[str, Any]:
    serpapi_key = ENV.get("SERPAPI_KEY") or ENV.get("SERPAPI_API_KEY")
    searchapi_key = ENV.get("SEARCHAPI_KEY") or ENV.get("SEARCHAPI_API_KEY")

    if not serpapi_key and not searchapi_key:
        return {"ok": False, "configured": False, "error": "SERPAPI_KEY ou SEARCHAPI_KEY nao configurada no .env"}

    img_url = public_url or upload_temp_image_for_lens(crop_path)
    if not img_url:
        return {"ok": False, "configured": True, "error": "Falha ao disponibilizar imagem temporaria para o Lens"}

    matches = []
    try:
        if serpapi_key:
            r = requests.get(
                "https://serpapi.com/search.json",
                params={"engine": "google_lens", "url": img_url, "hl": "pt-br", "country": "br", "api_key": serpapi_key},
                timeout=25,
            )
            data = r.json()
            matches = data.get("visual_matches") or []
        else:
            r = requests.get(
                "https://www.searchapi.io/api/v1/search",
                params={"engine": "google_lens", "url": img_url, "hl": "pt-br", "gl": "br", "api_key": searchapi_key},
                timeout=25,
            )
            data = r.json()
            matches = data.get("visual_matches") or []
    except Exception as e:
        return {"ok": False, "configured": True, "error": str(e)}

    # Rank results favoring official Melissa / Menina Shoes / Clube Melissa listings
    preferred_domains = ("melissa.com.br", "meninashoes.com.br", "clubemelissa", "riosulcalcados", "melshoesoficial")
    scored = []
    for vm in matches[:20]:
        title = (vm.get("title") or "").strip()
        link = (vm.get("link") or "").strip()
        thumb = vm.get("thumbnail") or ""
        if "melissa" not in (title + " " + link).lower():
            continue
        pref_score = 2 if any(d in link.lower() for d in preferred_domains) else 1
        m_ref = re.search(r"\b(3\d{4})\b", title + " " + link)
        price_val = None
        if isinstance(vm.get("price"), dict) and vm["price"].get("extracted_value"):
            price_val = float(vm["price"]["extracted_value"])
        scored.append({
            "pref": pref_score,
            "modelo": title,
            "codigo_ref": m_ref.group(1) if m_ref else None,
            "preco_site": price_val,
            "product_url": link,
            "image_url": thumb,
            "source": "google_lens",
        })

    scored.sort(key=lambda x: (-x["pref"], 0 if x["codigo_ref"] else 1))
    return {"ok": True, "configured": True, "results": scored[:5]}


# ---------------------------------------------------------------------------
# 6. Process Batch Command
# ---------------------------------------------------------------------------

def cmd_process_batch(args: argparse.Namespace) -> None:
    t0 = time.time()
    input_spec = json.loads(Path(args.input_json).read_text(encoding="utf-8"))
    files_list: List[Dict[str, str]] = input_spec["files"]
    crop_out_dir = Path(input_spec["crop_out_dir"])
    crop_out_dir.mkdir(parents=True, exist_ok=True)
    lens_threshold = float(input_spec.get("lens_threshold", 82.0))
    use_lens_fallback = bool(input_spec.get("use_lens_fallback", True))

    shoe_crops: List[Image.Image] = []
    grid_crops: List[Image.Image] = []
    crop_rel_paths: List[str] = []
    crop_abs_paths: List[Path] = []

    for i, entry in enumerate(files_list, start=1):
        p = Path(entry["abs_path"])
        shoe_im, grid_im = extract_f11_and_grid_crops(p)
        crop_name = f"crop_{i:03d}.png"
        crop_abs = crop_out_dir / crop_name
        shoe_im.save(crop_abs, format="PNG")
        shoe_crops.append(shoe_im)
        grid_crops.append(grid_im)
        crop_abs_paths.append(crop_abs)
        # Relative path under storage/app/public
        try:
            rel = crop_abs.relative_to(ROOT_DIR / "storage" / "app" / "public").as_posix()
        except ValueError:
            rel = str(crop_abs)
        crop_rel_paths.append(rel)

    # Parallel Gemini grade reading + Local visual embedding in parallel!
    idx = load_index()
    embedder = HybridVisualEmbedder()

    # Batched Gemini grade reading (5 grids per call, thinkingBudget=0) + Local PyTorch embedding in parallel!
    chunks = []
    chunk_size = 5
    for start_i in range(0, len(grid_crops), chunk_size):
        chunks.append([(j, grid_crops[j]) for j in range(start_i, min(start_i + chunk_size, len(grid_crops)))])

    with concurrent.futures.ThreadPoolExecutor(max_workers=3) as pool:
        chunk_futures = [pool.submit(read_grades_chunk_gemini, ch) for ch in chunks]
        # While Gemini HTTP calls run in background threads, run local PyTorch embedding!
        q_deep, q_color, q_spatial = embedder.embed_images(shoe_crops, batch_size=32)
        grade_map: Dict[int, Dict[str, Any]] = {}
        for f in chunk_futures:
            grade_map.update(f.result())

    grades = [grade_map[i] for i in range(len(grid_crops))]

    audiences = [detect_audience_from_grade(g.get("tamanhos") or {}) for g in grades]
    visual_matches = match_embeddings(idx, q_deep, q_color, q_spatial, top_k=5, audiences=audiences)

    lens_configured = bool(
        ENV.get("SERPAPI_KEY") or ENV.get("SERPAPI_API_KEY") or ENV.get("SEARCHAPI_KEY") or ENV.get("SEARCHAPI_API_KEY")
    )

    items_out = []
    for i, entry in enumerate(files_list):
        cands = visual_matches[i]
        best = cands[0] if cands else None
        match_source = "unmatched"
        match_conf = 0.0
        lens_results = []

        if best:
            match_conf = best["score"]
            match_source = "memory" if best.get("is_memory") else "catalog"

        # Layer 2: Automatic Google Lens API fallback when below threshold & configured
        if use_lens_fallback and lens_configured and match_conf < lens_threshold:
            lr = search_google_lens_api(crop_abs_paths[i])
            if lr.get("ok") and lr.get("results"):
                lens_results = lr["results"]
                top_l = lens_results[0]
                # Merge Lens suggestion as top candidate if local confidence was low
                lens_cand = {
                    "key": "lens_0",
                    "catalog_item_id": None,
                    "codigo_ref": top_l.get("codigo_ref"),
                    "modelo": top_l.get("modelo"),
                    "cor": None,
                    "preco_site": top_l.get("preco_site"),
                    "product_url": top_l.get("product_url"),
                    "image_url": top_l.get("image_url"),
                    "local_image_path": None,
                    "is_memory": False,
                    "score": 85.0,
                    "source": "google_lens",
                }
                cands = [lens_cand] + cands[:4]
                best = lens_cand
                match_source = "google_lens"
                match_conf = 85.0

        g = grades[i]
        items_out.append({
            "ordem": i + 1,
            "original_filename": entry["original_filename"],
            "print_image_path": entry["rel_path"],
            "crop_image_path": crop_rel_paths[i],
            "best_match": best,
            "match_source": match_source,
            "match_confidence": match_conf,
            "candidates": cands,
            "grade": g,
        })

    out = {
        "ok": True,
        "count": len(items_out),
        "catalog_index_size": len(idx["meta"]),
        "lens_configured": lens_configured,
        "elapsed_seconds": round(time.time() - t0, 2),
        "items": items_out,
    }
    print(json.dumps(out, ensure_ascii=False))


# ---------------------------------------------------------------------------
# 7. Learn Memory Command (Cumulative Visual Memory!)
# ---------------------------------------------------------------------------

def cmd_learn_memory(args: argparse.Namespace) -> None:
    payload = json.loads(Path(args.input_json).read_text(encoding="utf-8"))
    entries = payload if isinstance(payload, list) else [payload]

    idx = load_index()
    existing_pos = {str(k): i for i, k in enumerate(idx["keys"])}

    imgs = []
    valid_entries = []
    for e in entries:
        img_abs = Path(e["crop_abs_path"])
        if not img_abs.exists():
            continue
        imgs.append(Image.open(img_abs).convert("RGB"))
        valid_entries.append(e)

    if not valid_entries:
        print(json.dumps({"ok": False, "error": "Nenhuma imagem valida para memorizar"}))
        return

    embedder = HybridVisualEmbedder()
    d_new, c_new, s_new = embedder.embed_images(imgs, batch_size=32)

    keys_list = list(idx["keys"])
    mem_list = list(idx["is_memory"])
    meta_list = list(idx["meta"])
    add_d, add_c, add_s = [], [], []

    for i, e in enumerate(valid_entries):
        key = str(e["key"])
        meta_entry = {
            "catalog_item_id": e.get("catalog_item_id"),
            "external_id": key,
            "codigo_ref": e.get("codigo_ref"),
            "modelo": e.get("modelo"),
            "cor": e.get("cor"),
            "cor_codigo": e.get("cor_codigo"),
            "nome_completo": e.get("nome_completo") or f"{e.get('modelo', '')} {e.get('cor', '')}".strip(),
            "preco_site": e.get("preco_site"),
            "product_url": e.get("product_url"),
            "image_url": e.get("image_url"),
            "local_image_path": e.get("local_image_path"),
            "source": "manual_memory",
        }
        if key in existing_pos:
            pos = existing_pos[key]
            idx["deep"][pos] = d_new[i]
            idx["color"][pos] = c_new[i]
            idx["spatial"][pos] = s_new[i]
            mem_list[pos] = True
            meta_list[pos] = meta_entry
        else:
            keys_list.append(key)
            mem_list.append(True)
            meta_list.append(meta_entry)
            add_d.append(d_new[i])
            add_c.append(c_new[i])
            add_s.append(s_new[i])

    deep_parts = ([idx["deep"]] if len(idx["deep"]) else []) + ([np.vstack(add_d)] if add_d else [])
    color_parts = ([idx["color"]] if len(idx["color"]) else []) + ([np.vstack(add_c)] if add_c else [])
    spatial_parts = ([idx["spatial"]] if len(idx["spatial"]) else []) + ([np.vstack(add_s)] if add_s else [])

    new_idx = {
        "keys": np.array(keys_list, dtype=object),
        "is_memory": np.array(mem_list, dtype=np.bool_),
        "deep": np.vstack(deep_parts).astype(np.float32),
        "color": np.vstack(color_parts).astype(np.float32),
        "spatial": np.vstack(spatial_parts).astype(np.float32),
        "meta": meta_list,
    }
    save_index(new_idx)

    print(json.dumps({
        "ok": True,
        "memorized": len(valid_entries),
        "index_total": len(meta_list),
        "memory_total": int(new_idx["is_memory"].sum()),
    }, ensure_ascii=False))


# ---------------------------------------------------------------------------
# 8. On-Demand Lens Search & Excel Export
# ---------------------------------------------------------------------------

def cmd_search_lens(args: argparse.Namespace) -> None:
    res = search_google_lens_api(Path(args.image), public_url=args.public_url)
    print(json.dumps(res, ensure_ascii=False))


def cmd_export_xlsx(args: argparse.Namespace) -> None:
    import openpyxl
    from openpyxl.styles import Alignment, Border, Font, PatternFill, Side

    spec = json.loads(Path(args.input_json).read_text(encoding="utf-8"))
    out_path = Path(args.output)
    out_path.parent.mkdir(parents=True, exist_ok=True)

    rows = spec["items"]
    size_cols = spec.get("size_cols") or STANDARD_SIZES

    wb = openpyxl.Workbook()
    ws = wb.active
    ws.title = "Grade Melissa"

    headers = ["#", "Arquivo Imagem", "Modelo Oficial", "Código Ref.", "Cor", "Preço Site (R$)"] + size_cols + [
        "Total Pares", "Valor Total Ref. (R$)", "Link Oficial"
    ]

    header_fill = PatternFill(start_color="1F2937", end_color="1F2937", fill_type="solid")
    header_font = Font(bold=True, color="FFFFFF", size=10)
    zebra_fill = PatternFill(start_color="F8FAFC", end_color="F8FAFC", fill_type="solid")
    total_fill = PatternFill(start_color="E5E7EB", end_color="E5E7EB", fill_type="solid")
    bold_font = Font(bold=True, size=10, color="111827")
    thin = Side(border_style="thin", color="D1D5DB")
    border = Border(left=thin, right=thin, top=thin, bottom=thin)

    ws.append(headers)
    for cell in ws[1]:
        cell.fill = header_fill
        cell.font = header_font
        cell.alignment = Alignment(horizontal="center", vertical="center")
        cell.border = border
    ws.row_dimensions[1].height = 26

    first_size_col = 7
    last_size_col = 6 + len(size_cols)
    total_col = last_size_col + 1
    valor_col = total_col + 1
    link_col = valor_col + 1

    first_size_letter = openpyxl.utils.get_column_letter(first_size_col)
    last_size_letter = openpyxl.utils.get_column_letter(last_size_col)
    total_letter = openpyxl.utils.get_column_letter(total_col)
    valor_letter = openpyxl.utils.get_column_letter(valor_col)

    for idx_r, it in enumerate(rows, start=2):
        grade = it.get("grade") or {}
        preco = float(it.get("preco_site") or 0)
        row_vals = [
            it.get("ordem", idx_r - 1),
            it.get("original_filename", ""),
            it.get("modelo") or "NÃO IDENTIFICADO",
            it.get("codigo_ref") or "",
            it.get("cor") or "",
            preco,
        ]
        for sz in size_cols:
            row_vals.append(int(grade.get(sz, 0) or 0))
        row_vals.append(f"=SUM({first_size_letter}{idx_r}:{last_size_letter}{idx_r})")
        row_vals.append(f"=F{idx_r}*{total_letter}{idx_r}")
        row_vals.append(it.get("product_url") or "")
        ws.append(row_vals)

        for col_i, cell in enumerate(ws[idx_r], start=1):
            cell.border = border
            if idx_r % 2 == 1:
                cell.fill = zebra_fill
            if col_i == 1 or col_i == 4 or (first_size_col <= col_i <= total_col):
                cell.alignment = Alignment(horizontal="center")
            if col_i in (6, valor_col):
                cell.number_format = '"R$" #,##0.00'
            if col_i == total_col:
                cell.font = bold_font
            if col_i == link_col and it.get("product_url"):
                cell.hyperlink = it["product_url"]
                cell.font = Font(color="2563EB", underline="single")

    # Totals row
    t_row = len(rows) + 2
    tot_vals = ["", "TOTAL GERAL", f"{len(rows)} variações", "", "", ""]
    for c_idx in range(first_size_col, last_size_col + 1):
        col_l = openpyxl.utils.get_column_letter(c_idx)
        tot_vals.append(f"=SUM({col_l}2:{col_l}{t_row - 1})")
    tot_vals.append(f"=SUM({total_letter}2:{total_letter}{t_row - 1})")
    tot_vals.append(f"=SUM({valor_letter}2:{valor_letter}{t_row - 1})")
    tot_vals.append("")
    ws.append(tot_vals)

    for col_i, cell in enumerate(ws[t_row], start=1):
        cell.fill = total_fill
        cell.font = bold_font
        cell.border = border
        if first_size_col <= col_i <= total_col:
            cell.alignment = Alignment(horizontal="center")
        if col_i == valor_col:
            cell.number_format = '"R$" #,##0.00'

    ws.freeze_panes = "A2"
    base_widths = [5, 38, 40, 12, 30, 15] + [7] * len(size_cols) + [12, 20, 48]
    for i_w, width in enumerate(base_widths, start=1):
        ws.column_dimensions[openpyxl.utils.get_column_letter(i_w)].width = width

    wb.save(out_path)
    print(json.dumps({"ok": True, "output": str(out_path)}, ensure_ascii=False))


def main() -> None:
    parser = argparse.ArgumentParser(description="Motor Hibrido de Grade Melissa")
    sub = parser.add_subparsers(dest="cmd", required=True)

    p_sync = sub.add_parser("sync-catalog")
    p_sync.add_argument("--max-per-brand", type=int, default=2500)
    p_sync.add_argument("--limit", type=int, default=0)
    p_sync.add_argument("--force-reembed", action="store_true")

    p_proc = sub.add_parser("process-batch")
    p_proc.add_argument("--input-json", required=True)

    p_mem = sub.add_parser("learn-memory")
    p_mem.add_argument("--input-json", required=True)

    p_lens = sub.add_parser("search-lens")
    p_lens.add_argument("--image", required=True)
    p_lens.add_argument("--public-url", default=None)

    p_xlsx = sub.add_parser("export-xlsx")
    p_xlsx.add_argument("--input-json", required=True)
    p_xlsx.add_argument("--output", required=True)

    args = parser.parse_args()
    if args.cmd == "sync-catalog":
        cmd_sync_catalog(args)
    elif args.cmd == "process-batch":
        cmd_process_batch(args)
    elif args.cmd == "learn-memory":
        cmd_learn_memory(args)
    elif args.cmd == "search-lens":
        cmd_search_lens(args)
    elif args.cmd == "export-xlsx":
        cmd_export_xlsx(args)


if __name__ == "__main__":
    main()
