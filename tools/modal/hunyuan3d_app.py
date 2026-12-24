"""Modal serverless GPU endpoint running Tencent Hunyuan3D-2 / 2mv for KickCraft.

Deploy:
    python -m pip install modal
    modal setup
    modal secret create kickcraft-modal-secret MODAL_AUTH_TOKEN=<strong-random-token>
    modal deploy tools/modal/hunyuan3d_app.py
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

APP_NAME = "kickcraft-hunyuan3d"
SECRET_NAME = "kickcraft-modal-secret"
MAX_IMAGE_BYTES = 12 * 1024 * 1024
MAX_GLB_BYTES = 20 * 1024 * 1024
MAX_FACES = 49500
MIN_TRIANGLES = 1000
MAX_TRIANGLES = 50000
VALID_VIEWS = ("front", "left", "back", "right")

app = modal.App(APP_NAME)

weights_volume = modal.Volume.from_name("kickcraft-hunyuan3d-cache", create_if_missing=True)
outputs_volume = modal.Volume.from_name("kickcraft-hunyuan3d-outputs", create_if_missing=True)
auth_secret = modal.Secret.from_name(SECRET_NAME)

web_image = modal.Image.debian_slim(python_version="3.11").pip_install("fastapi[standard]")

gpu_image = (
    modal.Image.from_registry("nvidia/cuda:12.4.0-devel-ubuntu22.04", add_python="3.11")
    .entrypoint([])
    .apt_install(
        "git",
        "wget",
        "ninja-build",
        "build-essential",
        "libgl1",
        "libglib2.0-0",
        "libgomp1",
    )
    .env(
        {
            "TORCH_CUDA_ARCH_LIST": "8.0;8.6;8.9;9.0",
            "HF_HOME": "/root/.cache/huggingface",
            "HY3DGEN_MODELS": "/root/.cache/huggingface/hy3dgen",
            "U2NET_HOME": "/root/.cache/huggingface/u2net",
            "PYTHONUNBUFFERED": "1",
        }
    )
    .pip_install(
        "torch==2.5.1",
        "torchvision==0.20.1",
        "torchaudio==2.5.1",
        index_url="https://download.pytorch.org/whl/cu124",
    )
    .run_commands(
        "git clone --depth 1 https://github.com/Tencent-Hunyuan/Hunyuan3D-2.git /opt/hunyuan3d-2",
        "grep -Ev '^(bpy|gradio|diffusers|transformers|huggingface-hub|numpy)([<>=!~ ]|$)' /opt/hunyuan3d-2/requirements.txt > /tmp/hy3d-req.txt",
        "pip install --no-cache-dir 'numpy<2' 'huggingface-hub==0.28.1' 'transformers==4.48.3' 'diffusers==0.32.2'",
        "pip install --no-cache-dir -r /tmp/hy3d-req.txt",
        "pip install --no-cache-dir --no-deps -e /opt/hunyuan3d-2",
        "apt-get update && apt-get install -y --no-install-recommends clang && rm -rf /var/lib/apt/lists/*",
        "cd /opt/hunyuan3d-2/hy3dgen/texgen/custom_rasterizer && python3 setup.py install",
        "cd /opt/hunyuan3d-2/hy3dgen/texgen/differentiable_renderer && python3 setup.py install",
        "pip install --no-cache-dir fast-simplification",
        "apt-get update && apt-get install -y --no-install-recommends libopengl0 && rm -rf /var/lib/apt/lists/*",
        "git clone --depth 1 https://github.com/Tencent-Hunyuan/Hunyuan3D-2.1.git /opt/hunyuan3d-2-1",
    )
    .run_commands(
        "pip install --no-cache-dir pytorch-lightning 'torch==2.5.1' 'transformers==4.48.3' 'diffusers==0.32.2'",
    )
)


def _has_alpha_cutout(image: Any) -> bool:
    if image.mode != "RGBA":
        return False
    alpha = image.getchannel("A")
    extrema = alpha.getextrema()
    return extrema[0] < 245 and extrema[1] > 10


def _clean_and_decimate_mesh(mesh: Any, max_faces: int = MAX_FACES) -> Any:
    import trimesh

    if isinstance(mesh, trimesh.Scene):
        geometries = [g for g in mesh.dump(concatenate=False) if isinstance(g, trimesh.Trimesh)]
        if not geometries:
            raise RuntimeError("Generated shape contains no mesh geometry")
        mesh = trimesh.util.concatenate(geometries) if len(geometries) > 1 else geometries[0]

    mesh.update_faces(mesh.nondegenerate_faces())
    mesh.remove_unreferenced_vertices()
    parts = [p for p in mesh.split(only_watertight=False) if len(p.faces) > 0]
    if parts:
        largest = max(len(p.faces) for p in parts)
        kept = [p for p in parts if len(p.faces) >= max(50, int(largest * 0.05))]
        if kept:
            mesh = trimesh.util.concatenate(kept) if len(kept) > 1 else kept[0]

    if len(mesh.faces) > max_faces:
        mesh = mesh.simplify_quadric_decimation(face_count=max_faces)
        mesh.update_faces(mesh.nondegenerate_faces())
        mesh.remove_unreferenced_vertices()
    return mesh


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

    # Match KickCraft local preview scale (~0.3 m bounding extent centered at origin).
    bounds = mesh.bounds
    extent = float(np.max(bounds[1] - bounds[0]))
    if extent <= 0:
        raise RuntimeError("Generated mesh has zero spatial extent")
    center = (bounds[0] + bounds[1]) / 2.0
    mesh.apply_translation(-center)
    mesh.apply_scale(0.3 / extent)

    # Ensure vertex normals exist and are valid before glTF export.
    _ = mesh.vertex_normals
    return mesh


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
        if acc.get("count", 0) > 150000:
            raise RuntimeError(f"Geometry accessor count {acc.get('count')} exceeds 150000 limit")
    if "indices" in prim:
        count = accessors[prim["indices"]]["count"]
    else:
        count = accessors[attrs["POSITION"]]["count"]
    triangles = count // 3
    if triangles < MIN_TRIANGLES or triangles > MAX_TRIANGLES:
        raise RuntimeError(f"Triangle count {triangles} outside allowed range {MIN_TRIANGLES}-{MAX_TRIANGLES}")
    mat = (gltf.get("materials") or [{}])[prim.get("material", 0)]
    tex_idx = ((mat.get("pbrMetallicRoughness") or {}).get("baseColorTexture") or {}).get("index")
    if tex_idx is None:
        raise RuntimeError("Exported GLB missing baseColorTexture")
    textures = gltf.get("textures") or []
    images = gltf.get("images") or []
    if tex_idx >= len(textures) or textures[tex_idx].get("source", -1) >= len(images):
        raise RuntimeError("Exported GLB texture reference is invalid")
    return {"triangles": triangles, "bytes": len(glb_bytes)}


def _recenter_rgba(image: Any, border_ratio: float = 0.14) -> Any:
    import numpy as np
    from PIL import Image

    if image.mode != "RGBA":
        return image.convert("RGB")
    alpha = np.asarray(image)[..., 3]
    nz = np.argwhere(alpha > 0)
    if nz.size == 0:
        raise ValueError("Image is fully transparent")
    min_r, min_c = nz.min(axis=0)
    max_r, max_c = nz.max(axis=0)
    cropped = image.crop((int(min_c), int(min_r), int(max_c) + 1, int(max_r) + 1))
    w, h = cropped.size
    bw = int(w * border_ratio)
    bh = int(h * border_ratio)
    nw, nh = w + 2 * bw, h + 2 * bh
    sq = max(nw, nh)
    canvas = Image.new("RGBA", (sq, sq), (255, 255, 255, 0))
    canvas.paste(cropped, ((sq - nw) // 2 + bw, (sq - nh) // 2 + bh))
    return canvas


def _clean_white_reference(image: Any, size: int = 512) -> Any:
    import numpy as np
    from PIL import Image

    if image.mode != "RGBA":
        return image.convert("RGB").resize((size, size), Image.Resampling.LANCZOS)

    resized = image.resize((size, size), Image.Resampling.LANCZOS)
    arr = np.asarray(resized, dtype=np.float32)
    alpha = np.clip((arr[..., 3:4] / 255.0 - 0.08) / 0.92, 0.0, 1.0) ** 1.25
    rgb = arr[..., :3] * alpha + 255.0 * (1.0 - alpha)
    return Image.fromarray(np.clip(np.rint(rgb), 0, 255).astype(np.uint8), mode="RGB")


def _build_realesrgan_upscaler(device: str = "cuda"):
    import torch
    import torch.nn as nn
    import torch.nn.functional as F
    from huggingface_hub import hf_hub_download
    from PIL import Image

    class _ResidualDenseBlock(nn.Module):
        def __init__(self, nf: int = 64, gc: int = 32):
            super().__init__()
            self.conv1 = nn.Conv2d(nf, gc, 3, 1, 1)
            self.conv2 = nn.Conv2d(nf + gc, gc, 3, 1, 1)
            self.conv3 = nn.Conv2d(nf + 2 * gc, gc, 3, 1, 1)
            self.conv4 = nn.Conv2d(nf + 3 * gc, gc, 3, 1, 1)
            self.conv5 = nn.Conv2d(nf + 4 * gc, nf, 3, 1, 1)
            self.lrelu = nn.LeakyReLU(negative_slope=0.2, inplace=True)

        def forward(self, x):
            x1 = self.lrelu(self.conv1(x))
            x2 = self.lrelu(self.conv2(torch.cat((x, x1), 1)))
            x3 = self.lrelu(self.conv3(torch.cat((x, x1, x2), 1)))
            x4 = self.lrelu(self.conv4(torch.cat((x, x1, x2, x3), 1)))
            x5 = self.conv5(torch.cat((x, x1, x2, x3, x4), 1))
            return x5 * 0.2 + x

    class _RRDB(nn.Module):
        def __init__(self, nf: int = 64, gc: int = 32):
            super().__init__()
            self.rdb1 = _ResidualDenseBlock(nf, gc)
            self.rdb2 = _ResidualDenseBlock(nf, gc)
            self.rdb3 = _ResidualDenseBlock(nf, gc)

        def forward(self, x):
            out = self.rdb1(x)
            out = self.rdb2(out)
            out = self.rdb3(out)
            return out * 0.2 + x

    class _RRDBNet(nn.Module):
        def __init__(self):
            super().__init__()
            self.conv_first = nn.Conv2d(3, 64, 3, 1, 1)
            self.body = nn.Sequential(*[_RRDB(64, 32) for _ in range(23)])
            self.conv_body = nn.Conv2d(64, 64, 3, 1, 1)
            self.conv_up1 = nn.Conv2d(64, 64, 3, 1, 1)
            self.conv_up2 = nn.Conv2d(64, 64, 3, 1, 1)
            self.conv_hr = nn.Conv2d(64, 64, 3, 1, 1)
            self.conv_last = nn.Conv2d(64, 3, 3, 1, 1)
            self.lrelu = nn.LeakyReLU(negative_slope=0.2, inplace=True)

        def forward(self, x):
            feat = self.conv_first(x)
            body_feat = self.conv_body(self.body(feat))
            feat = feat + body_feat
            feat = self.lrelu(self.conv_up1(F.interpolate(feat, scale_factor=2, mode="nearest")))
            feat = self.lrelu(self.conv_up2(F.interpolate(feat, scale_factor=2, mode="nearest")))
            return self.conv_last(self.lrelu(self.conv_hr(feat)))

    try:
        ckpt_path = hf_hub_download("lllyasviel/Annotators", "RealESRGAN_x4plus.pth")
        state = torch.load(ckpt_path, map_location="cpu", weights_only=True)
        for key in ("params_ema", "params", "state_dict"):
            if isinstance(state, dict) and key in state:
                state = state[key]
                break
        model = _RRDBNet()
        model.load_state_dict(state, strict=True)
        model = model.eval().half().to(device)
        print("Loaded RealESRGAN_x4plus upscaler cleanly")

        def _upscale(pil_img: Any, out_size: int) -> Any:
            import numpy as np

            arr = np.asarray(pil_img.convert("RGB"), dtype=np.float32) / 255.0
            tensor = torch.from_numpy(arr).permute(2, 0, 1).unsqueeze(0).half().to(device)
            with torch.inference_mode():
                sr = model(tensor).float().clamp_(0.0, 1.0)
            out = (sr[0].permute(1, 2, 0).cpu().numpy() * 255.0).round().astype(np.uint8)
            img = Image.fromarray(out, mode="RGB")
            if img.size != (out_size, out_size):
                img = img.resize((out_size, out_size), Image.Resampling.LANCZOS)
            return img

        return _upscale
    except Exception as exc:
        print(f"RealESRGAN fallback to Lanczos+Unsharp ({type(exc).__name__}: {exc})")
        from PIL import ImageFilter

        def _fallback_upscale(pil_img: Any, out_size: int) -> Any:
            img = pil_img.convert("RGB").resize((out_size, out_size), Image.Resampling.LANCZOS)
            return img.filter(ImageFilter.UnsharpMask(radius=1.2, percent=95, threshold=3))

        return _fallback_upscale


def _select_paint_views(render: Any, multiview_ref: bool, max_views: int = 12):
    import torch

    base_azims = [0, 90, 180, 270, 0, 180]
    base_elevs = [0, 0, 0, 0, 90, -90]
    if multiview_ref:
        base_weights = [1.0, 0.9, 0.85, 0.9, 0.45, 0.45]
    else:
        base_weights = [1.0, 0.5, 0.5, 0.5, 0.35, 0.35]

    candidates = []
    for azim in range(0, 360, 30):
        candidates.append((azim, 20, 0.72))
        candidates.append((azim, -20, 0.48))

    tris = render.vtx_pos[render.pos_idx.long()]
    areas = 0.5 * torch.linalg.norm(
        torch.cross(tris[:, 1] - tris[:, 0], tris[:, 2] - tris[:, 0], dim=-1),
        dim=-1,
    )
    total_area = float(areas.sum().clamp(min=1e-8))
    num_faces = len(areas)
    covered = torch.zeros(num_faces, dtype=torch.bool, device=render.device)

    def _visible_mask(elev: int, azim: int):
        if hasattr(render, "render_alpha"):
            alpha_idx = render.render_alpha(elev, azim, resolution=[512, 512], return_type="th")
            fids = alpha_idx.reshape(-1).long()
        else:
            _, pos_clip = render.get_pos_from_mvp(elev, azim, None, None)
            rast_out, _ = render.raster_rasterize(pos_clip, render.pos_idx, resolution=[512, 512])
            fids = rast_out[0, ..., -1].reshape(-1).long()
        fids = torch.unique(fids[fids > 0]) - 1
        seen = torch.zeros(num_faces, dtype=torch.bool, device=render.device)
        if fids.numel() > 0:
            seen[fids] = True
        return seen

    selected_azims = list(base_azims)
    selected_elevs = list(base_elevs)
    selected_weights = list(base_weights)
    for azim, elev in zip(base_azims, base_elevs):
        covered |= _visible_mask(elev, azim)

    cand_masks = [_visible_mask(elev, azim) for azim, elev, _ in candidates]
    used = [False] * len(candidates)
    while len(selected_azims) < max_views:
        best_idx = -1
        best_score = 0.0
        best_ratio = 0.0
        for idx, (azim, elev, _) in enumerate(candidates):
            if used[idx]:
                continue
            new_faces = cand_masks[idx] & (~covered)
            inc_ratio = float(areas[new_faces].sum()) / total_area
            # Favor +20 upper angles so tongue, laces, collar rim, and toebox get covered.
            score = inc_ratio * (1.25 if elev == 20 else 0.9)
            if score > best_score:
                best_score = score
                best_ratio = inc_ratio
                best_idx = idx
        if best_idx < 0 or best_ratio < 0.002:
            break
        used[best_idx] = True
        azim, elev, weight = candidates[best_idx]
        selected_azims.append(azim)
        selected_elevs.append(elev)
        selected_weights.append(weight)
        covered |= cand_masks[best_idx]

    return selected_elevs, selected_azims, selected_weights


def _bake_views_evenly(render: Any, views: list[Any], elevs: list[int], azims: list[int], weights: list[float], bake_exp: int = 6):
    import torch

    project_textures = []
    project_cos_maps = []
    for view, elev, azim, weight in zip(views, elevs, azims, weights):
        tex, cos_map, _ = render.back_project(view, elev, azim)
        project_textures.append(tex)
        project_cos_maps.append(weight * (cos_map ** bake_exp))

    channel = project_textures[0].shape[-1]
    texture_merge = torch.zeros(render.texture_size + (channel,), device=render.device)
    trust_map_merge = torch.zeros(render.texture_size + (1,), device=render.device)
    for tex, cos_map in zip(project_textures, project_cos_maps):
        view_sum = (cos_map > 0).sum()
        if view_sum == 0:
            continue
        painted_sum = ((cos_map > 0) * (trust_map_merge > 0)).sum()
        if painted_sum / view_sum > 0.9999:
            continue
        texture_merge += tex * cos_map
        trust_map_merge += cos_map
    texture_merge = texture_merge / torch.clamp(trust_map_merge, min=1e-8)
    return texture_merge, (trust_map_merge > 1e-8)


def _smooth_uv_inpaint_and_pad(render: Any, texture_th: Any, mask_th: Any):
    import cv2
    import numpy as np
    import torch

    tex_np = texture_th.detach().cpu().numpy().astype(np.float32)
    mask_np = mask_th.squeeze(-1).detach().cpu().numpy().astype(bool)
    tex_h, tex_w, channels = tex_np.shape

    vtx_pos, pos_idx, vtx_uv, uv_idx = render.get_mesh()
    num_vtx = vtx_pos.shape[0]
    uv_x = np.clip(np.rint(vtx_uv[:, 0] * (tex_w - 1)).astype(np.int64), 0, tex_w - 1)
    uv_y = np.clip(np.rint((1.0 - vtx_uv[:, 1]) * (tex_h - 1)).astype(np.int64), 0, tex_h - 1)

    flat_uv_idx = uv_idx.reshape(-1)
    flat_vtx_idx = pos_idx.reshape(-1)
    sample_y = uv_y[flat_uv_idx]
    sample_x = uv_x[flat_uv_idx]
    sample_valid = mask_np[sample_y, sample_x]

    vtx_sum = np.zeros((num_vtx, channels), dtype=np.float32)
    vtx_cnt = np.zeros(num_vtx, dtype=np.float32)
    if np.any(sample_valid):
        np.add.at(vtx_sum, flat_vtx_idx[sample_valid], tex_np[sample_y[sample_valid], sample_x[sample_valid]])
        np.add.at(vtx_cnt, flat_vtx_idx[sample_valid], 1.0)

    vtx_mask = vtx_cnt > 0
    vtx_color = np.zeros((num_vtx, channels), dtype=np.float32)
    vtx_color[vtx_mask] = vtx_sum[vtx_mask] / vtx_cnt[vtx_mask, None]
    mean_color = tex_np[mask_np].mean(axis=0) if np.any(mask_np) else np.array([0.7, 0.7, 0.7], dtype=np.float32)

    edges = np.concatenate(
        [pos_idx[:, [0, 1]], pos_idx[:, [1, 2]], pos_idx[:, [2, 0]], pos_idx[:, [1, 0]], pos_idx[:, [2, 1]], pos_idx[:, [0, 2]]],
        axis=0,
    )
    src = edges[:, 0]
    dst = edges[:, 1]
    diff = vtx_pos[src] - vtx_pos[dst]
    edge_w = 1.0 / np.maximum(np.sum(diff * diff, axis=1), 1e-8)

    for _ in range(64):
        uncolored = ~vtx_mask
        if not np.any(uncolored):
            break
        usable = vtx_mask[dst] & uncolored[src]
        if not np.any(usable):
            break
        acc_c = np.zeros((num_vtx, channels), dtype=np.float32)
        acc_w = np.zeros(num_vtx, dtype=np.float32)
        np.add.at(acc_c, src[usable], vtx_color[dst[usable]] * edge_w[usable, None])
        np.add.at(acc_w, src[usable], edge_w[usable])
        updated = uncolored & (acc_w > 0)
        if not np.any(updated):
            break
        vtx_color[updated] = acc_c[updated] / acc_w[updated, None]
        vtx_mask[updated] = True

    if np.any(~vtx_mask):
        vtx_color[~vtx_mask] = mean_color

    tex_np = np.clip(tex_np, 0.0, 1.0)
    seed_mask = mask_np.copy()
    missing_verts = ~mask_np[sample_y, sample_x]
    if np.any(missing_verts):
        my = sample_y[missing_verts]
        mx = sample_x[missing_verts]
        tex_np[my, mx] = np.clip(vtx_color[flat_vtx_idx[missing_verts]], 0.0, 1.0)
        seed_mask[my, mx] = True

    # Pyramid push-pull fills small occluded holes and UV gutters smoothly without Voronoi blobs.
    curr_rgb = np.where(seed_mask[..., None], tex_np, 0.0).astype(np.float32)
    curr_w = seed_mask.astype(np.float32)
    levels = [(curr_rgb, seed_mask)]
    while min(curr_w.shape) > 4:
        nh = max(2, curr_w.shape[0] // 2)
        nw = max(2, curr_w.shape[1] // 2)
        next_sum = cv2.resize(curr_rgb * curr_w[..., None], (nw, nh), interpolation=cv2.INTER_AREA)
        next_w = cv2.resize(curr_w, (nw, nh), interpolation=cv2.INTER_AREA)
        valid = next_w > 1e-6
        next_rgb = np.zeros_like(next_sum)
        if np.any(valid):
            next_rgb[valid] = next_sum[valid] / next_w[valid, None]
        levels.append((next_rgb, valid))
        curr_rgb = next_rgb
        curr_w = next_w

    coarsest_rgb, coarsest_valid = levels[-1]
    filled = np.where(coarsest_valid[..., None], coarsest_rgb, mean_color[None, None, :]).astype(np.float32)
    for rgb_lvl, valid_lvl in reversed(levels[:-1]):
        up = cv2.resize(filled, (valid_lvl.shape[1], valid_lvl.shape[0]), interpolation=cv2.INTER_LINEAR)
        filled = np.where(valid_lvl[..., None], rgb_lvl, up)

    return torch.from_numpy(np.clip(filled, 0.0, 1.0)).to(texture_th.device)


def _derive_micro_normal_map(albedo_u8: Any) -> Any:
    import cv2
    import numpy as np
    from PIL import Image

    luma = cv2.cvtColor(albedo_u8, cv2.COLOR_RGB2GRAY).astype(np.float32) / 255.0
    # High-pass relief turns stitching, perforations, and grain into subtle tangent normals.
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
        mesh.visual = trimesh.visual.TextureVisuals(uv=mesh.visual.uv, image=albedo_img, material=mat)
        glb_bytes = trimesh.exchange.gltf.export_glb(mesh, include_normals=True, unitize_normals=True)
        if len(glb_bytes) <= MAX_GLB_BYTES - (512 * 1024):
            return glb_bytes
    return glb_bytes


@app.cls(
    image=gpu_image,
    gpu=os.environ.get("MODAL_GPU", "H100"),
    volumes={
        "/root/.cache/huggingface": weights_volume,
        "/outputs": outputs_volume,
    },
    retries=0,
    timeout=900,
    scaledown_window=30,
)
class Hunyuan3DWorker:
    @modal.enter()
    def init_state(self):
        self.torch = None
        self.pipeline_cls = None
        self.rembg = None
        self.single_shape = None
        self.mv_shape = None
        self.render = None
        self.mv_paint = None
        self.upscaler = None
        self.uv_wrap_fn = None

    def _ensure_loaded(self):
        if self.mv_paint is not None:
            return
        import sys
        import huggingface_hub
        import torch

        for p in ("/opt/hunyuan3d-2-1/hy3dpaint", "/opt/hunyuan3d-2"):
            if p not in sys.path:
                sys.path.insert(0, p)

        from hy3dgen.rembg import BackgroundRemover
        from hy3dgen.shapegen import Hunyuan3DDiTFlowMatchingPipeline
        from hy3dgen.texgen.differentiable_renderer.mesh_render import MeshRender
        from hy3dgen.texgen.pipelines import Hunyuan3DTexGenConfig
        from hy3dgen.texgen.utils.multiview_utils import Multiview_Diffusion_Net
        from hy3dgen.texgen.utils.uv_warp_utils import mesh_uv_wrap

        model_dir = huggingface_hub.snapshot_download(
            repo_id="tencent/Hunyuan3D-2",
            allow_patterns=["hunyuan3d-paint-v2-0/*"],
        )
        mv_ckpt_path = os.path.join(model_dir, "hunyuan3d-paint-v2-0")
        tex_cfg = Hunyuan3DTexGenConfig(mv_ckpt_path, mv_ckpt_path, "hunyuan3d-paint-v2-0")

        render = MeshRender(default_resolution=2048, texture_size=2048)
        render.bake_angle_thres = 82
        render.bake_unreliable_kernel_size = 2

        self.torch = torch
        self.pipeline_cls = Hunyuan3DDiTFlowMatchingPipeline
        self.rembg = BackgroundRemover()
        self.render = render
        self.mv_paint = Multiview_Diffusion_Net(tex_cfg)
        self.upscaler = _build_realesrgan_upscaler("cuda")
        self.uv_wrap_fn = mesh_uv_wrap
        weights_volume.commit()

    def _shape_pipeline(self, multiview: bool):
        if multiview:
            if self.mv_shape is None:
                self.mv_shape = self.pipeline_cls.from_pretrained(
                    "tencent/Hunyuan3D-2mv",
                    subfolder="hunyuan3d-dit-v2-mv",
                    use_safetensors=True,
                    device="cuda",
                )
                # Standard full-precision VAE preserves smooth Swooshes without turbo-VAE clipping.
                weights_volume.commit()
            return self.mv_shape
        if self.single_shape is None:
            self.single_shape = self.pipeline_cls.from_pretrained(
                "tencent/Hunyuan3D-2",
                subfolder="hunyuan3d-dit-v2-0",
                use_safetensors=True,
                device="cuda",
            )
            # Standard full-precision VAE preserves smooth Swooshes without turbo-VAE clipping.
            weights_volume.commit()
        return self.single_shape

    @staticmethod
    def _blend_photo_details(
        render: Any,
        base_albedo_th: Any,
        view_images: list[tuple[str, Any]],
    ) -> Any:
        import math
        import numpy as np
        import torch
        import torch.nn.functional as F
        from hy3dgen.texgen.differentiable_renderer.mesh_render import linear_grid_put_2d
        from PIL import Image

        if not view_images or getattr(render, "vtx_uv", None) is None:
            return base_albedo_th

        view_azim_map = {"front": 90.0, "left": 180.0, "back": 270.0, "right": 0.0}
        dev = base_albedo_th.device
        uv_h, uv_w = base_albedo_th.shape[:2]
        base_bchw = base_albedo_th.permute(2, 0, 1).unsqueeze(0).contiguous()
        luma_w = torch.tensor([0.299, 0.587, 0.114], device=dev, dtype=torch.float32)

        v0 = render.vtx_pos[render.pos_idx[:, 0].long()]
        v1 = render.vtx_pos[render.pos_idx[:, 1].long()]
        v2 = render.vtx_pos[render.pos_idx[:, 2].long()]
        face_nrm = torch.cross(v1 - v0, v2 - v0, dim=-1)
        vtx_nrm = torch.zeros_like(render.vtx_pos)
        for corner in range(3):
            vtx_nrm.index_add_(0, render.pos_idx[:, corner].long(), face_nrm)
        vtx_nrm = F.normalize(vtx_nrm, dim=-1)

        vtx_pos_b = render.vtx_pos.unsqueeze(0)
        vtx_nrm_b = vtx_nrm.unsqueeze(0)
        vtx_uv_b = render.vtx_uv.unsqueeze(0)
        ortho_inv = 2.0 / float(getattr(render, "ortho_scale", 1.2))
        up_world = torch.tensor([0.0, 0.0, 1.0], device=dev, dtype=torch.float32)
        cam_dist = float(getattr(render, "camera_distance", 1.45))

        def _make_pos_clip(elev: float, azim: float, roll: float, s: float, tx: float, ty: float, persp: float):
            el, az, rl = math.radians(elev), math.radians(azim), math.radians(roll)
            cam_pos = torch.tensor(
                [cam_dist * math.cos(el) * math.cos(az), cam_dist * math.cos(el) * math.sin(az), cam_dist * math.sin(el)],
                device=dev,
                dtype=torch.float32,
            )
            lookat = -cam_pos / torch.clamp(cam_pos.norm(), min=1e-6)
            right = torch.cross(lookat, up_world, dim=0)
            right = right / torch.clamp(right.norm(), min=1e-6)
            up = torch.cross(right, lookat, dim=0)
            up = up / torch.clamp(up.norm(), min=1e-6)
            cr, sr = math.cos(rl), math.sin(rl)
            r_rot = right * cr + up * sr
            u_rot = -right * sr + up * cr
            dp = render.vtx_pos - cam_pos[None, :]
            x_cam = (dp * r_rot[None, :]).sum(-1)
            y_cam = (dp * u_rot[None, :]).sum(-1)
            z_cam = (dp * (-lookat)[None, :]).sum(-1)
            w_clip = torch.clamp(1.0 + persp * (-z_cam - cam_dist), min=0.25)
            pos_clip = torch.stack(
                [
                    x_cam * ortho_inv * s + tx * w_clip,
                    y_cam * ortho_inv * s + ty * w_clip,
                    (-z_cam - 1.0) * w_clip,
                    w_clip,
                ],
                dim=-1,
            ).unsqueeze(0).contiguous()
            return pos_clip, cam_pos

        def _sample_base_at_rast(rast_out: Any) -> Any:
            uv, _ = render.raster_interpolate(vtx_uv_b, rast_out, render.uv_idx)
            uv_grid = torch.stack([uv[..., 0] * 2.0 - 1.0, uv[..., 1] * 2.0 - 1.0], dim=-1)
            rgb = F.grid_sample(base_bchw, uv_grid, mode="bilinear", padding_mode="border", align_corners=True)
            return rgb[0].permute(1, 2, 0), uv

        def _eval_pose(
            params: list[float],
            res: int,
            ref_rgb: Any,
            ref_alpha: Any,
            ref_dx: Any,
            ref_dy: Any,
        ) -> tuple[float, float]:
            pos_clip, _ = _make_pos_clip(*params)
            rast_out, _ = render.raster_rasterize(pos_clip, render.pos_idx, resolution=(res, res))
            mask = (rast_out[0, ..., -1] > 0).float()
            inter = (mask * ref_alpha).sum()
            union = (mask + ref_alpha - mask * ref_alpha).sum().clamp(min=1.0)
            iou = float((inter / union).item())
            if iou < 0.25:
                return 2.5 * (1.0 - iou) + 1.0, iou
            pred_rgb, _ = _sample_base_at_rast(rast_out)
            both = mask * ref_alpha
            both_cnt = both.sum().clamp(min=1.0)
            rgb_l1 = float((((pred_rgb - ref_rgb).abs().mean(dim=-1) * both).sum() / both_cnt).item())
            pred_luma = (pred_rgb * luma_w).sum(-1)
            mx = both[:, 1:] * both[:, :-1]
            my = both[1:, :] * both[:-1, :]
            pdx = (pred_luma[:, 1:] - pred_luma[:, :-1]).abs()
            pdy = (pred_luma[1:, :] - pred_luma[:-1, :]).abs()
            edge_l1 = float(((((pdx - ref_dx).abs() * mx).sum() + ((pdy - ref_dy).abs() * my).sum()) / both_cnt).item())
            return 1.8 * (1.0 - iou) + 1.5 * rgb_l1 + 1.5 * edge_l1, iou

        acc_rgb = torch.zeros(uv_h, uv_w, 3, device=dev, dtype=torch.float32)
        acc_w = torch.zeros(uv_h, uv_w, 1, device=dev, dtype=torch.float32)
        max_conf = torch.zeros(uv_h, uv_w, 1, device=dev, dtype=torch.float32)

        for view_name, rgba_img in view_images:
            if view_name not in view_azim_map:
                continue
            base_az = view_azim_map[view_name]
            hi_res = 1536
            centered = _recenter_rgba(rgba_img, border_ratio=0.14)
            clean_hi = _clean_white_reference(centered, size=hi_res)
            ref_rgb_hi = torch.from_numpy(np.asarray(clean_hi, dtype=np.float32) / 255.0).to(dev)
            if centered.mode == "RGBA":
                a_np = np.asarray(centered.resize((hi_res, hi_res), Image.Resampling.BILINEAR), dtype=np.float32)[..., 3] / 255.0
            else:
                a_np = (np.asarray(clean_hi, dtype=np.float32).mean(axis=-1) < 248.0).astype(np.float32)
            alpha_hi = torch.from_numpy(a_np).to(dev)

            def _downsample_ref(sz: int):
                r = F.interpolate(ref_rgb_hi.permute(2, 0, 1).unsqueeze(0), size=(sz, sz), mode="area")[0].permute(1, 2, 0)
                a = (F.interpolate(alpha_hi[None, None], size=(sz, sz), mode="area")[0, 0] > 0.5).float()
                lum = (r * luma_w).sum(-1)
                return r, a, (lum[:, 1:] - lum[:, :-1]).abs(), (lum[1:, :] - lum[:-1, :]).abs()

            r128, a128, dx128, dy128 = _downsample_ref(128)
            r224, a224, dx224, dy224 = _downsample_ref(224)

            p_nz = torch.nonzero(a128 > 0.5)
            pos_clip0, _ = _make_pos_clip(-14.0, base_az, 0.0, 1.0, 0.0, 0.0, 0.14)
            rast0, _ = render.raster_rasterize(pos_clip0, render.pos_idx, resolution=(128, 128))
            m0 = rast0[0, ..., -1] > 0
            r_nz = torch.nonzero(m0)
            if p_nz.numel() == 0 or r_nz.numel() == 0:
                continue

            h_p = float((p_nz[:, 0].max() - p_nz[:, 0].min()).clamp(min=1))
            w_p = float((p_nz[:, 1].max() - p_nz[:, 1].min()).clamp(min=1))
            h_r = float((r_nz[:, 0].max() - r_nz[:, 0].min()).clamp(min=1))
            w_r = float((r_nz[:, 1].max() - r_nz[:, 1].min()).clamp(min=1))
            s0 = float(min(max(0.5 * (h_p / h_r + w_p / w_r), 0.72), 1.38))
            cy_p = float((p_nz[:, 0].float().mean() / 128.0) * 2.0 - 1.0)
            cx_p = float((p_nz[:, 1].float().mean() / 128.0) * 2.0 - 1.0)
            cy_r = float((r_nz[:, 0].float().mean() / 128.0) * 2.0 - 1.0)
            cx_r = float((r_nz[:, 1].float().mean() / 128.0) * 2.0 - 1.0)
            dx_c, dy_c = cx_p - cx_r, cy_p - cy_r

            best_loss, best_p = 1e9, [-14.0, base_az, 0.0, s0, 0.0, 0.0, 0.14]
            for sx_sgn in (1.0, -1.0):
                for sy_sgn in (1.0, -1.0):
                    cand = [-14.0, base_az, 0.0, s0, sx_sgn * dx_c, sy_sgn * dy_c, 0.14]
                    l_val, _ = _eval_pose(cand, 128, r128, a128, dx128, dy128)
                    if l_val < best_loss:
                        best_loss, best_p = l_val, cand

            tx0, ty0 = best_p[4], best_p[5]
            for el in (-24.0, -20.0, -16.0, -12.0, -8.0, -4.0):
                for d_az in (-12.0, -6.0, 0.0, 6.0, 12.0):
                    for persp in (0.12, 0.30, 0.50):
                        cand = [el, base_az + d_az, 0.0, s0, tx0, ty0, persp]
                        l_val, _ = _eval_pose(cand, 128, r128, a128, dx128, dy128)
                        if l_val < best_loss:
                            best_loss, best_p = l_val, cand

            bounds = [
                (-28.0, -2.0),
                (base_az - 16.0, base_az + 16.0),
                (-10.0, 10.0),
                (0.72, 1.28),
                (-0.22, 0.22),
                (-0.22, 0.22),
                (0.05, 0.72),
            ]
            best_loss, best_iou = _eval_pose(best_p, 224, r224, a224, dx224, dy224)
            step = [4.0, 4.0, 2.5, 0.08, 0.06, 0.06, 0.14]
            for _ in range(4):
                for idx in range(7):
                    lo, hi = bounds[idx]
                    for direction in (-1.0, 1.0):
                        cand = list(best_p)
                        cand[idx] = min(max(cand[idx] + direction * step[idx], lo), hi)
                        l_val, iou_val = _eval_pose(cand, 224, r224, a224, dx224, dy224)
                        if l_val < best_loss:
                            best_loss, best_iou, best_p = l_val, iou_val, cand
                step = [v * 0.45 for v in step]

            print(
                f"Photo refine [{view_name}]: iou={best_iou:.3f} elev={best_p[0]:.1f} az={best_p[1]:.1f} "
                f"roll={best_p[2]:.1f} scale={best_p[3]:.3f} persp={best_p[6]:.2f}",
                flush=True,
            )
            if best_iou < 0.84:
                continue

            pos_clip_hi, cam_pos = _make_pos_clip(*best_p)
            rast_hi, _ = render.raster_rasterize(pos_clip_hi, render.pos_idx, resolution=(hi_res, hi_res))
            fg = rast_hi[0, ..., -1] > 0
            if int(fg.sum().item()) == 0:
                continue

            pred_rgb_hi, uv_hi = _sample_base_at_rast(rast_hi)
            world_pos, _ = render.raster_interpolate(vtx_pos_b, rast_hi, render.pos_idx)
            world_nrm, _ = render.raster_interpolate(vtx_nrm_b, rast_hi, render.pos_idx)
            world_pos = world_pos[0]
            world_nrm = F.normalize(world_nrm[0], dim=-1)

            dist_cam = (world_pos - cam_pos[None, None, :]).norm(dim=-1)
            view_dir = F.normalize(cam_pos[None, None, :] - world_pos, dim=-1)
            cos_cam = (world_nrm * view_dir).sum(-1)
            if float((cos_cam[fg] > 0).float().mean().item()) < 0.5:
                cos_cam = -cos_cam
            t_cos = torch.clamp((cos_cam - 0.55) / 0.23, 0.0, 1.0)
            w_cos = t_cos * t_cos * (3.0 - 2.0 * t_cos)

            ref_safe = -F.max_pool2d(-((alpha_hi > 0.72).float()[None, None]), kernel_size=13, stride=1, padding=6)[0, 0]
            mesh_safe = -F.max_pool2d(-(fg.float()[None, None]), kernel_size=13, stride=1, padding=6)[0, 0]

            d_min_src = dist_cam * fg.float() + 9.0 * (1.0 - fg.float())
            d_max_src = dist_cam * fg.float()
            d_min15 = -F.max_pool2d(-d_min_src[None, None], kernel_size=15, stride=1, padding=7)[0, 0]
            d_max15 = F.max_pool2d(d_max_src[None, None], kernel_size=15, stride=1, padding=7)[0, 0]
            depth_safe = ((d_max15 - d_min15) < 0.025).float()

            # Protect detached 3D laces and inner-cavity rim leaks from cross-layer color bleeding.
            d_max29 = F.max_pool2d(d_max_src[None, None], kernel_size=29, stride=1, padding=14)[0, 0]
            protruding = ((d_max29 - dist_cam) > 0.045) & fg
            ref_luma = (ref_rgb_hi * luma_w).sum(-1)
            pred_luma = (pred_rgb_hi * luma_w).sum(-1)
            mismatch_lace = protruding & (ref_luma > pred_luma + 0.12)

            w_hi = w_cos * ref_safe * mesh_safe * depth_safe * (~mismatch_lace).float()
            if view_name == "back":
                # Keep dark shoe-cavity shadow in the upper collar from staining bright heel piping.
                upper_half = torch.arange(hi_res, device=dev)[:, None] < int(0.48 * hi_res)
                cavity_leak = upper_half & (ref_luma < 0.34) & (pred_luma > 0.52)
                w_hi = w_hi * (~cavity_leak).float()
            elif view_name == "front":
                # On perspective-foreshortened front shots, fade misaligned mudguard/lace boundaries softly.
                w_hi = w_hi * torch.exp(-(((ref_luma - pred_luma) / 0.20) ** 2))
            agree = fg & (w_hi > 0.25)
            ref_rgb_adj = ref_rgb_hi
            if int(agree.sum().item()) > 100:
                mean_pred = pred_rgb_hi[agree].mean(dim=0)
                mean_ref = ref_rgb_hi[agree].mean(dim=0).clamp(min=1e-4)
                gain = torch.clamp(mean_pred / mean_ref, 0.93, 1.07)
                ref_rgb_adj = torch.clamp(ref_rgb_hi * (0.5 + 0.5 * gain)[None, None, :], 0.0, 1.0)

            sel = (fg & (w_hi > 1e-4)).view(-1)
            if int(sel.sum().item()) == 0:
                continue
            uv_sel = uv_hi[0].contiguous().view(-1, 2)[sel][:, [1, 0]]
            rgb_sel = (ref_rgb_adj * w_hi[..., None]).contiguous().view(-1, 3)[sel]
            w_sel = w_hi.contiguous().view(-1, 1)[sel]

            sum_rgb, _ = linear_grid_put_2d(uv_h, uv_w, uv_sel, rgb_sel, return_count=True)
            sum_w, _ = linear_grid_put_2d(uv_h, uv_w, uv_sel, w_sel, return_count=True)
            view_conf = linear_grid_put_2d(uv_h, uv_w, uv_sel, w_sel, return_count=False)
            acc_rgb = acc_rgb + sum_rgb
            acc_w = acc_w + sum_w
            max_conf = torch.maximum(max_conf, view_conf)

        # Fill any sparse single-texel scatter gaps inside blended UV regions cleanly.
        for _ in range(2):
            empty = acc_w <= 1e-6
            if not bool(empty.any().item()):
                break
            nb_rgb = F.avg_pool2d(acc_rgb.permute(2, 0, 1).unsqueeze(0), 3, 1, 1)[0].permute(1, 2, 0)
            nb_w = F.avg_pool2d(acc_w.permute(2, 0, 1).unsqueeze(0), 3, 1, 1)[0].permute(1, 2, 0)
            nb_c = F.max_pool2d(max_conf.permute(2, 0, 1).unsqueeze(0), 3, 1, 1)[0].permute(1, 2, 0)
            fill = empty & (nb_w > 1e-5)
            if not bool(fill.any().item()):
                break
            fill3 = fill.expand_as(acc_rgb)
            acc_rgb = torch.where(fill3, nb_rgb, acc_rgb)
            acc_w = torch.where(fill, nb_w, acc_w)
            max_conf = torch.where(fill, nb_c, max_conf)

        photo_rgb = acc_rgb / torch.clamp(acc_w, min=1e-6)
        blend = torch.clamp(max_conf, 0.0, 1.0) * 0.96
        return base_albedo_th * (1.0 - blend) + photo_rgb * blend

    def _paint_mesh(self, mesh: Any, view_images: list[tuple[str, Any]], seed: int = 1234) -> tuple[Any, Any, Any, Any]:
        import numpy as np
        from PIL import Image

        images = [img for _, img in view_images]

        refs = [_clean_white_reference(_recenter_rgba(img, border_ratio=0.14), size=512) for img in images]
        mesh = self.uv_wrap_fn(mesh)
        self.render.load_mesh(mesh)

        # Symmetrical base + upper +20° views prevent greedy -20° sole angles from clipping side Swooshes or heel logos.
        elevs = [0, 0, 0, 0, 90, -90, 20, 20, 20, 20, 20, 20]
        azims = [0, 90, 180, 270, 0, 180, 30, 90, 150, 210, 270, 330]
        weights = [1.0, 1.0, 1.0, 1.0, 0.45, 0.45, 0.7, 0.85, 0.7, 0.7, 0.85, 0.7]
        normal_maps = [
            self.render.render_normal(elev, azim, use_abs_coor=True, return_type="pl")
            for elev, azim in zip(elevs, azims)
        ]
        position_maps = [
            self.render.render_position(elev, azim, return_type="pl")
            for elev, azim in zip(elevs, azims)
        ]
        camera_info = [
            (((azim // 30) + 9) % 12) // {-20: 1, 0: 1, 20: 1, -90: 3, 90: 3}[elev]
            + {-20: 0, 0: 12, 20: 24, -90: 36, 90: 40}[elev]
            for azim, elev in zip(azims, elevs)
        ]

        self.torch.manual_seed(int(seed))
        self.torch.cuda.manual_seed_all(int(seed))
        multiviews = self.mv_paint(refs, normal_maps + position_maps, camera_info)
        upscaled = [self.upscaler(view, 2048) for view in multiviews]

        albedo_th, albedo_mask = _bake_views_evenly(self.render, upscaled, elevs, azims, weights, bake_exp=6)
        albedo_th = _smooth_uv_inpaint_and_pad(self.render, albedo_th, albedo_mask)
        albedo_th = self._blend_photo_details(self.render, albedo_th, view_images)
        albedo_u8 = np.clip(np.rint(albedo_th.detach().cpu().numpy() * 255.0), 0, 255).astype(np.uint8)

        albedo_img = Image.fromarray(albedo_u8, mode="RGB")
        orm_img = _derive_orm_map(albedo_u8)
        normal_img = _derive_micro_normal_map(albedo_u8)
        return mesh, albedo_img, orm_img, normal_img

    @modal.method()
    def generate(self, job_id: str, views_b64: dict[str, str], use_masks: bool = False, seed: int = 1234) -> dict[str, Any]:
        import time
        from PIL import Image

        try:
            t_start = time.monotonic()
            self._ensure_loaded()
            print(f"[{job_id}] Loaded in {time.monotonic() - t_start:.1f}s", flush=True)

            processed: dict[str, Image.Image] = {}
            for view in VALID_VIEWS:
                if view not in views_b64:
                    continue
                raw = base64.b64decode(views_b64[view])
                image = Image.open(io.BytesIO(raw))
                if not (use_masks and _has_alpha_cutout(image)):
                    image = self.rembg(image.convert("RGB"))
                else:
                    image = image.convert("RGBA")
                processed[view] = image

            if "front" not in processed:
                raise ValueError("Front view image is required")

            generator = self.torch.Generator(device="cuda").manual_seed(int(seed))
            with self.torch.inference_mode():
                if len(processed) == 1:
                    shape_pipe = self._shape_pipeline(False)
                    mesh = shape_pipe(
                        image=processed["front"],
                        num_inference_steps=50,
                        octree_resolution=512,
                        num_chunks=65536,
                        generator=generator,
                        output_type="trimesh",
                    )[0]
                    paint_inputs = [("front", processed["front"])]
                else:
                    # hunyuan3d-dit-v2-mv accepts front/left/back/right dictionary conditioning.
                    mv_input = {k: processed[k] for k in ("front", "left", "back", "right") if k in processed}
                    shape_pipe = self._shape_pipeline(True)
                    mesh = shape_pipe(
                        image=mv_input,
                        num_inference_steps=50,
                        octree_resolution=512,
                        num_chunks=65536,
                        generator=generator,
                        output_type="trimesh",
                    )[0]
                    paint_inputs = [(k, processed[k]) for k in ("front", "left", "back", "right") if k in processed]

                mesh = _clean_and_decimate_mesh(mesh, MAX_FACES)
                print(f"[{job_id}] Shape {len(mesh.faces)} tris at {time.monotonic() - t_start:.1f}s", flush=True)
                self.torch.cuda.empty_cache()
                mesh, albedo_img, orm_img, normal_img = self._paint_mesh(mesh, paint_inputs, seed=seed)
                print(f"[{job_id}] Paint done at {time.monotonic() - t_start:.1f}s", flush=True)

            mesh = _normalize_single_mesh(mesh)
            glb_bytes = _export_pbr_glb_within_limit(mesh, albedo_img, orm_img, normal_img)
            stats = _validate_kickcraft_glb(glb_bytes)

            os.makedirs("/outputs", exist_ok=True)
            out_path = f"/outputs/{job_id}.glb"
            with open(out_path, "wb") as handle:
                handle.write(glb_bytes)
            outputs_volume.commit()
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

    web_app = FastAPI(title="KickCraft Hunyuan3D Endpoint")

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
        return {"ok": True, "provider": "modal", "model": "hunyuan3d-2"}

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
        job_id = str(uuid.uuid4())
        call = Hunyuan3DWorker().generate.spawn(job_id, cleaned, use_masks=use_masks, seed=seed)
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
            raise HTTPException(status_code=404, detail="Model not ready or expired")
        with open(path, "rb") as handle:
            data = handle.read()
        return Response(content=data, media_type="model/gltf-binary")

    return web_app
