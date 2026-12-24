"""Modal serverless GPU endpoint running Microsoft TRELLIS (image & multi-view) for KickCraft.

Kept separate from tools/modal/hunyuan3d_app.py so both Modal engines can be tested
and compared independently while keeping the same KickCraft HTTP contract.

Deploy:
    python -m modal deploy tools/modal/trellis_app.py
"""

from __future__ import annotations

import base64
import hmac
import io
import json
import os
import struct
import uuid
from typing import Any

import modal

APP_NAME = "kickcraft-trellis"
SECRET_NAME = "kickcraft-modal-secret"
MAX_IMAGE_BYTES = 12 * 1024 * 1024
MAX_GLB_BYTES = 20 * 1024 * 1024
MAX_FACES = 49500
MIN_TRIANGLES = 1000
MAX_TRIANGLES = 50000
MAX_ACCESSORS = 150000
VALID_VIEWS = ("front", "left", "back", "right")

app = modal.App(APP_NAME)

weights_volume = modal.Volume.from_name("kickcraft-trellis-cache", create_if_missing=True)
outputs_volume = modal.Volume.from_name("kickcraft-trellis-outputs", create_if_missing=True)
auth_secret = modal.Secret.from_name(SECRET_NAME)

web_image = modal.Image.debian_slim(python_version="3.11").pip_install("fastapi[standard]")

gpu_image = (
    modal.Image.from_registry("nvidia/cuda:12.1.1-devel-ubuntu22.04", add_python="3.11")
    .entrypoint([])
    .apt_install(
        "git",
        "wget",
        "ninja-build",
        "build-essential",
        "libgl1",
        "libglib2.0-0",
        "libgomp1",
        "libglm-dev",
        "clang",
    )
    .env(
        {
            "CUDA_HOME": "/usr/local/cuda",
            "TORCH_CUDA_ARCH_LIST": "8.0;8.6;8.9;9.0",
            "HF_HOME": "/root/.cache/huggingface",
            "TORCH_HOME": "/root/.cache/huggingface/torch",
            "U2NET_HOME": "/root/.cache/huggingface/u2net",
            "ATTN_BACKEND": "xformers",
            "SPCONV_ALGO": "native",
            "PYTHONUNBUFFERED": "1",
        }
    )
    .pip_install(
        "torch==2.4.0",
        "torchvision==0.19.0",
        index_url="https://download.pytorch.org/whl/cu121",
    )
    .pip_install(
        "xformers==0.0.27.post2",
        index_url="https://download.pytorch.org/whl/cu121",
    )
    .pip_install(
        "numpy==1.26.4",
        "setuptools<75",
        "wheel",
        "ninja",
    )
    .pip_install(
        "spconv-cu120",
        "kaolin==0.17.0",
        find_links="https://nvidia-kaolin.s3.us-east-2.amazonaws.com/torch-2.4.0_cu121.html",
    )
    .pip_install(
        "pillow",
        "imageio",
        "imageio-ffmpeg",
        "tqdm",
        "easydict",
        "opencv-python-headless",
        "scipy",
        "rembg",
        "onnxruntime",
        "trimesh",
        "open3d",
        "xatlas",
        "pyvista",
        "pymeshfix",
        "igraph",
        "transformers==4.48.3",
        "huggingface-hub==0.28.1",
        "safetensors",
        "git+https://github.com/EasternJournalist/utils3d.git@9a4eb15e4021b67b12c460c7057d642626897ec8",
    )
    .run_commands(
        "git clone --depth 1 https://github.com/NVlabs/nvdiffrast.git /tmp/nvdiffrast && pip install --no-cache-dir --no-build-isolation /tmp/nvdiffrast",
        "git clone --depth 1 --recurse-submodules https://github.com/JeffreyXiang/diffoctreerast.git /tmp/diffoctreerast && pip install --no-cache-dir --no-build-isolation /tmp/diffoctreerast",
        "git clone --depth 1 --recursive https://github.com/autonomousvision/mip-splatting.git /tmp/mip-splatting && pip install --no-cache-dir --no-build-isolation /tmp/mip-splatting/submodules/diff-gaussian-rasterization/",
        "git clone --depth 1 https://github.com/microsoft/TRELLIS.git /opt/trellis",
        "rm -rf /tmp/nvdiffrast /tmp/diffoctreerast /tmp/mip-splatting",
    )
    .run_commands(
        "apt-get update && apt-get install -y --no-install-recommends libegl1 libopengl0 libglvnd0 libglx0 libxrender1 libxext6 libgl1-mesa-dri libusb-1.0-0 libxi6 libxmu6 libxinerama1 libxcursor1 libxrandr2 libxxf86vm1 && rm -rf /var/lib/apt/lists/*",
        "pip install --no-cache-dir 'numpy==1.26.4' 'opencv-python-headless<4.12'",
        "rm -rf /opt/trellis && git clone --depth 1 --recurse-submodules https://github.com/microsoft/TRELLIS.git /opt/trellis",
        "python -c \"import sys; sys.path.insert(0, '/opt/trellis'); import numpy, torch, xformers, spconv, kaolin, nvdiffrast.torch, diffoctreerast, diff_gaussian_rasterization, open3d, xatlas, pyvista, pymeshfix, igraph, utils3d, rembg, trimesh, cv2; from trellis.pipelines import TrellisImageTo3DPipeline; from trellis.utils import postprocessing_utils; print('TRELLIS IMPORTS OK numpy=' + numpy.__version__)\"",
    )
)


def _has_alpha_cutout(image: Any) -> bool:
    if image.mode != "RGBA":
        return False
    extrema = image.getchannel("A").getextrema()
    return extrema[0] < 245 and extrema[1] > 10


def _normalize_single_mesh(mesh_or_scene: Any) -> Any:
    import numpy as np
    import trimesh

    if isinstance(mesh_or_scene, trimesh.Scene):
        geometries = [g for g in mesh_or_scene.dump(concatenate=False) if isinstance(g, trimesh.Trimesh)]
        if not geometries:
            raise RuntimeError("Generated scene contains no mesh geometry")
        mesh = trimesh.util.concatenate(geometries) if len(geometries) > 1 else geometries[0]
    else:
        mesh = mesh_or_scene

    if not isinstance(mesh, trimesh.Trimesh) or len(mesh.faces) < 2:
        raise RuntimeError("Generated mesh is empty")

    bounds = mesh.bounds
    extent = float(np.max(bounds[1] - bounds[0]))
    if extent <= 0:
        raise RuntimeError("Generated mesh has zero spatial extent")
    center = (bounds[0] + bounds[1]) / 2.0
    mesh.apply_translation(-center)
    mesh.apply_scale(0.3 / extent)
    _ = mesh.vertex_normals
    return mesh


def _derive_micro_normal_map(albedo_u8: Any) -> Any:
    import cv2
    import numpy as np
    from PIL import Image

    luma = cv2.cvtColor(albedo_u8, cv2.COLOR_RGB2GRAY).astype(np.float32) / 255.0
    detail = luma - cv2.GaussianBlur(luma, (0, 0), 5.0)
    gx = cv2.Sobel(detail, cv2.CV_32F, 1, 0, ksize=3) * 0.45
    gy = cv2.Sobel(detail, cv2.CV_32F, 0, 1, ksize=3) * 0.45
    nz = np.ones_like(gx)
    norm = np.sqrt(gx * gx + gy * gy + nz * nz)
    n_rgb = np.stack([(-gx / norm) * 0.5 + 0.5, (gy / norm) * 0.5 + 0.5, (nz / norm) * 0.5 + 0.5], axis=-1)
    return Image.fromarray(np.clip(np.rint(n_rgb * 255.0), 0, 255).astype(np.uint8), mode="RGB")


def _derive_orm_map(albedo_u8: Any) -> Any:
    import cv2
    import numpy as np
    from PIL import Image

    luma = cv2.cvtColor(albedo_u8, cv2.COLOR_RGB2GRAY).astype(np.float32) / 255.0
    cavity = np.clip((cv2.GaussianBlur(luma, (0, 0), 5.0) - luma) * 3.5, 0.0, 1.0)
    occ = np.clip(np.rint((1.0 - cavity * 0.35) * 255.0), 150, 255).astype(np.uint8)
    rough = np.clip(np.rint((0.56 + cavity * 0.28) * 255.0), 120, 225).astype(np.uint8)
    metal = np.zeros_like(rough, dtype=np.uint8)
    return Image.fromarray(np.stack([occ, rough, metal], axis=-1), mode="RGB")


def _export_pbr_glb_within_limit(mesh: Any, albedo_img: Any, orm_img: Any, normal_img: Any) -> bytes:
    import trimesh
    from PIL import Image

    for aux_size in (None, 1024):
        orm_cur = orm_img.resize((aux_size, aux_size), Image.Resampling.LANCZOS) if aux_size else orm_img
        nrm_cur = normal_img.resize((aux_size, aux_size), Image.Resampling.LANCZOS) if aux_size else normal_img
        mat = trimesh.visual.material.PBRMaterial(
            baseColorTexture=albedo_img,
            metallicRoughnessTexture=orm_cur,
            normalTexture=nrm_cur,
            baseColorFactor=[255, 255, 255, 255],
            metallicFactor=1.0,
            roughnessFactor=1.0,
        )
        mesh.visual = trimesh.visual.TextureVisuals(uv=mesh.visual.uv, material=mat)
        _ = mesh.vertex_normals
        glb_bytes = mesh.export(file_type="glb")
        if len(glb_bytes) <= MAX_GLB_BYTES:
            return glb_bytes

    albedo_1024 = albedo_img.resize((1024, 1024), Image.Resampling.LANCZOS)
    orm_1024 = orm_img.resize((1024, 1024), Image.Resampling.LANCZOS)
    nrm_1024 = normal_img.resize((1024, 1024), Image.Resampling.LANCZOS)
    mesh.visual = trimesh.visual.TextureVisuals(
        uv=mesh.visual.uv,
        material=trimesh.visual.material.PBRMaterial(
            baseColorTexture=albedo_1024,
            metallicRoughnessTexture=orm_1024,
            normalTexture=nrm_1024,
            baseColorFactor=[255, 255, 255, 255],
            metallicFactor=1.0,
            roughnessFactor=1.0,
        ),
    )
    _ = mesh.vertex_normals
    return mesh.export(file_type="glb")


def _validate_kickcraft_glb(glb_bytes: bytes) -> dict[str, int]:
    if len(glb_bytes) < 28 or len(glb_bytes) > MAX_GLB_BYTES:
        raise RuntimeError(f"Exported GLB size out of bounds ({len(glb_bytes)} bytes)")
    magic, version, length, json_len, json_type = struct.unpack("<4sIIII", glb_bytes[:20])
    if magic != b"glTF" or version != 2 or length != len(glb_bytes) or json_type != 0x4E4F534A:
        raise RuntimeError("Invalid GLB container header")
    gltf = json.loads(glb_bytes[20 : 20 + json_len].decode("utf-8"))
    if gltf.get("extensionsRequired") or gltf.get("animations") or gltf.get("skins"):
        raise RuntimeError("Exported GLB must be static and uncompressed")
    meshes = gltf.get("meshes") or []
    if len(meshes) != 1 or len(meshes[0].get("primitives") or []) != 1:
        raise RuntimeError(f"KickCraft preview requires 1 mesh and 1 primitive, got {len(meshes)} meshes")
    prim = meshes[0]["primitives"][0]
    attrs = prim.get("attributes") or {}
    for key in ("POSITION", "NORMAL", "TEXCOORD_0"):
        if key not in attrs:
            raise RuntimeError(f"Exported GLB missing required attribute {key}")
    accessors = gltf.get("accessors") or []
    for acc in accessors:
        if acc.get("count", 0) > MAX_ACCESSORS:
            raise RuntimeError(f"Geometry accessor count {acc.get('count')} exceeds {MAX_ACCESSORS} limit")
    if "indices" in prim:
        count = accessors[prim["indices"]]["count"]
    else:
        count = accessors[attrs["POSITION"]]["count"]
    triangles = int(count // 3)
    if triangles < MIN_TRIANGLES or triangles > MAX_TRIANGLES:
        raise RuntimeError(f"Triangle count {triangles} must be between {MIN_TRIANGLES} and {MAX_TRIANGLES}")
    textures = gltf.get("textures") or []
    materials = gltf.get("materials") or []
    has_base_tex = any(
        isinstance((m.get("pbrMetallicRoughness") or {}).get("baseColorTexture"), dict) for m in materials
    )
    if not textures or not has_base_tex:
        raise RuntimeError("Exported GLB is missing embedded baseColorTexture")
    return {"triangles": triangles, "bytes": len(glb_bytes)}


@app.cls(
    image=gpu_image,
    gpu=os.environ.get("MODAL_GPU", "H100"),
    volumes={"/weights": weights_volume, "/outputs": outputs_volume},
    timeout=900,
    scaledown_window=30,
)
class TrellisWorker:
    pipeline: Any = None
    postprocess: Any = None

    def _ensure_loaded(self) -> None:
        if self.pipeline is not None:
            return
        import sys

        os.environ["HF_HOME"] = "/weights/hf"
        os.environ["HF_HUB_CACHE"] = "/weights/hf/hub"
        os.environ["TORCH_HOME"] = "/weights/torch"
        os.environ["U2NET_HOME"] = "/weights/u2net"
        os.makedirs("/weights/hf/hub", exist_ok=True)
        os.makedirs("/weights/torch", exist_ok=True)
        os.makedirs("/weights/u2net", exist_ok=True)

        import torch

        sys.path.insert(0, "/opt/trellis")
        from trellis.pipelines import TrellisImageTo3DPipeline
        from trellis.utils import postprocessing_utils

        self.torch = torch
        self.pipeline = TrellisImageTo3DPipeline.from_pretrained("microsoft/TRELLIS-image-large")
        self.pipeline.cuda()
        self.postprocess = postprocessing_utils
        weights_volume.commit()

    @modal.method()
    def generate(
        self,
        job_id: str,
        views_b64: dict[str, str],
        use_masks: bool = False,
        seed: int = 1234,
        mode: str = "stochastic",
    ) -> dict[str, Any]:
        import time
        import numpy as np
        from PIL import Image

        try:
            t_start = time.monotonic()
            self._ensure_loaded()
            print(f"[{job_id}] TRELLIS loaded in {time.monotonic() - t_start:.1f}s", flush=True)

            ordered_images: list[Image.Image] = []
            for view in VALID_VIEWS:
                if view not in views_b64:
                    continue
                raw = base64.b64decode(views_b64[view])
                img = Image.open(io.BytesIO(raw))
                if use_masks and _has_alpha_cutout(img):
                    ordered_images.append(img.convert("RGBA"))
                else:
                    ordered_images.append(img.convert("RGB"))

            if not ordered_images or "front" not in views_b64:
                raise ValueError("Front view image is required")

            mv_mode = mode if mode in ("stochastic", "multidiffusion") else "stochastic"
            # Do NOT use inference_mode(): postprocessing_utils.to_glb runs autograd in bake_texture(mode="opt").
            with self.torch.no_grad():
                if len(ordered_images) == 1:
                    outputs = self.pipeline.run(
                        ordered_images[0],
                        seed=int(seed),
                        sparse_structure_sampler_params={"steps": 16, "cfg_strength": 7.5},
                        slat_sampler_params={"steps": 16, "cfg_strength": 3.5},
                        formats=["mesh", "gaussian"],
                        preprocess_image=True,
                    )
                else:
                    outputs = self.pipeline.run_multi_image(
                        ordered_images,
                        seed=int(seed),
                        sparse_structure_sampler_params={"steps": 20, "cfg_strength": 7.5},
                        slat_sampler_params={"steps": 20, "cfg_strength": 3.5},
                        formats=["mesh", "gaussian"],
                        preprocess_image=True,
                        mode=mv_mode,
                    )

            raw_mesh = outputs["mesh"][0]
            raw_faces = int(len(raw_mesh.faces))
            print(f"[{job_id}] TRELLIS raw {raw_faces} tris at {time.monotonic() - t_start:.1f}s", flush=True)

            # Target ~45k faces pre-xatlas so mincut/fill_holes settles safely under KickCraft's 50k limit.
            target_faces = 45000.0
            glb_mesh = None
            for _ in range(3):
                simplify = min(0.98, max(0.0, 1.0 - target_faces / max(raw_faces, 1)))
                candidate = self.postprocess.to_glb(
                    outputs["gaussian"][0],
                    raw_mesh,
                    simplify=simplify,
                    fill_holes=True,
                    fill_holes_max_size=0.04,
                    texture_size=2048,
                    verbose=True,
                )
                print(
                    f"[{job_id}] TRELLIS to_glb simplify={simplify:.4f} -> {len(candidate.faces)} tris "
                    f"at {time.monotonic() - t_start:.1f}s",
                    flush=True,
                )
                if len(candidate.faces) <= MAX_FACES:
                    glb_mesh = candidate
                    break
                target_faces *= 0.80

            if glb_mesh is None or len(glb_mesh.faces) > MAX_FACES:
                raise RuntimeError(f"Mesh still exceeds {MAX_FACES} triangles after simplify")

            glb_mesh = _normalize_single_mesh(glb_mesh)
            albedo_img = glb_mesh.visual.material.baseColorTexture.convert("RGB")
            albedo_u8 = np.asarray(albedo_img, dtype=np.uint8)
            orm_img = _derive_orm_map(albedo_u8)
            normal_img = _derive_micro_normal_map(albedo_u8)

            glb_bytes = _export_pbr_glb_within_limit(glb_mesh, albedo_img, orm_img, normal_img)
            stats = _validate_kickcraft_glb(glb_bytes)

            os.makedirs("/outputs", exist_ok=True)
            with open(f"/outputs/{job_id}.glb", "wb") as handle:
                handle.write(glb_bytes)
            outputs_volume.commit()
            print(f"[{job_id}] Done {stats} in {time.monotonic() - t_start:.1f}s", flush=True)
            return {"job_id": job_id, **stats}
        except Exception as exc:
            raise RuntimeError(f"{type(exc).__name__}: {exc}") from None


@app.function(
    image=web_image,
    volumes={"/outputs": outputs_volume},
    secrets=[auth_secret],
    scaledown_window=120,
)
@modal.asgi_app()
def web():
    from fastapi import FastAPI, Header, HTTPException
    from fastapi.responses import JSONResponse, Response
    from modal.functions import FunctionCall

    web_app = FastAPI(title="KickCraft TRELLIS API")

    def require_auth(authorization: str | None) -> None:
        expected = os.environ.get("MODAL_AUTH_TOKEN", "").strip()
        if not expected:
            raise HTTPException(status_code=503, detail="Server auth token not configured")
        if not authorization or not authorization.startswith("Bearer "):
            raise HTTPException(status_code=401, detail="Missing bearer token")
        provided = authorization[7:].strip()
        if not hmac.compare_digest(provided, expected):
            raise HTTPException(status_code=401, detail="Invalid bearer token")

    @web_app.get("/health")
    def health():
        return {"ok": True, "provider": "modal", "model": "trellis-image-large"}

    @web_app.post("/generate")
    def generate(payload: dict[str, Any], authorization: str | None = Header(default=None)):
        require_auth(authorization)
        images = payload.get("images")
        if not isinstance(images, dict) or "front" not in images:
            raise HTTPException(status_code=400, detail="Front view image is required")
        cleaned: dict[str, str] = {}
        for view, encoded in images.items():
            if view not in VALID_VIEWS or not isinstance(encoded, str) or not encoded:
                raise HTTPException(status_code=400, detail=f"Invalid view payload: {view}")
            raw_b64 = encoded.split(",")[-1]
            try:
                decoded = base64.b64decode(raw_b64, validate=True)
            except Exception:
                raise HTTPException(status_code=400, detail=f"Invalid base64 image for {view}")
            if len(decoded) < 32 or len(decoded) > MAX_IMAGE_BYTES:
                raise HTTPException(status_code=400, detail=f"Image size out of range for {view}")
            cleaned[view] = raw_b64

        use_masks = bool(payload.get("use_masks", False))
        seed = int(payload.get("seed", 1234))
        mode = str(payload.get("mode", "stochastic"))
        job_id = str(uuid.uuid4())
        call = TrellisWorker().generate.spawn(job_id, cleaned, use_masks=use_masks, seed=seed, mode=mode)
        return {"task_id": call.object_id, "job_id": job_id, "status": "queued"}

    @web_app.get("/status/{task_id}")
    def status(task_id: str, authorization: str | None = Header(default=None)):
        require_auth(authorization)
        if not task_id or len(task_id) > 200:
            raise HTTPException(status_code=400, detail="Invalid task ID")
        try:
            call = FunctionCall.from_id(task_id)
            result = call.get(timeout=0)
            return {
                "status": "success",
                "progress": 100,
                "job_id": result["job_id"],
                "triangles": result["triangles"],
                "bytes": result["bytes"],
            }
        except TimeoutError:
            return JSONResponse(content={"status": "processing", "progress": 50}, status_code=200)
        except Exception as exc:
            return JSONResponse(content={"status": "failed", "error": str(exc)[:300]}, status_code=200)

    @web_app.get("/download/{job_id}")
    def download(job_id: str, authorization: str | None = Header(default=None)):
        require_auth(authorization)
        try:
            parsed = str(uuid.UUID(job_id, version=4))
        except ValueError:
            raise HTTPException(status_code=400, detail="Invalid job ID")
        outputs_volume.reload()
        path = f"/outputs/{parsed}.glb"
        if not os.path.isfile(path):
            raise HTTPException(status_code=404, detail="Generated model not found")
        with open(path, "rb") as handle:
            data = handle.read()
        return Response(content=data, media_type="model/gltf-binary")

    return web_app
