#!/usr/bin/env python3
"""
Builds a simplified 3D Toyota RAV4 (6th generation look) for the 3D showroom.

    python3 tools/showroom/build_rav4.py

writes assets/models/showroom/rav4.glb. No extra libraries needed.

The car is made from code, not scanned: the body is a series of cross-sections
("slices") along the car's length that are joined into a smooth skin, plus simple
shapes for wheels, lights, grille, mirrors, roof rails and the interior.

Every part uses one of the showroom's named materials, so the colour pickers
work: Paint, Roof (black on two-tone colours), Glass, Rims, Tyres, Seats,
Interior, Trim, Grille, Lights, TailLights, Underbody.

Axes match the other showroom models: metres, X = forward (front at +X),
Y = up, Z = right-hand side of the car.
"""
import json
import math
import os
import struct

OUT = os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', '..', 'assets', 'models', 'showroom', 'rav4.glb')

# ---------------------------------------------------------------- dimensions
# Real RAV4: 4.60 m long, 1.855 m wide, 1.685 m tall, 2.69 m wheelbase.
XF, XR = 2.30, -2.30          # front / rear bumper
FA, RA = 1.37, -1.32          # front / rear axle
WHEEL_R = 0.36                # tyre radius (225/60 R18)
TRACK_Z = 0.80                # wheel centre distance from the middle
W0 = 0.927                    # half the body width
COWL_X = 0.95                 # where the bonnet meets the windscreen
REAR_X = -2.12                # where the cabin ends and the tailgate begins
ROOF_Y = 1.635                # underside of the roof panel
GLASS_FRONT, GLASS_TOP_F = 0.97, 0.12     # windscreen base / top (x)
GLASS_TOP_R, GLASS_REAR = -1.86, -2.22    # rear window top / base (x)

# ---------------------------------------------------------------- materials
def mat(name, rgba, metal, rough, alpha=False, emissive=None):
    m = {'name': name, 'pbrMetallicRoughness': {'baseColorFactor': rgba, 'metallicFactor': metal, 'roughnessFactor': rough},
         'doubleSided': True}
    if alpha:
        m['alphaMode'] = 'BLEND'
    if emissive:
        m['emissiveFactor'] = emissive
    return m

MATERIALS = [
    mat('Paint', [0.75, 0.75, 0.75, 1], 0.55, 0.32),
    mat('Roof', [0.75, 0.75, 0.75, 1], 0.25, 0.42),
    mat('Glass', [0.015, 0.018, 0.022, 0.86], 0.0, 0.08, alpha=True),
    mat('Tyres', [0.035, 0.035, 0.035, 1], 0.0, 0.9),
    mat('Rims', [0.035, 0.035, 0.04, 1], 0.6, 0.3),
    mat('Seats', [0.06, 0.06, 0.06, 1], 0.0, 0.75),
    mat('Interior', [0.09, 0.09, 0.1, 1], 0.0, 0.8),
    mat('Trim', [0.85, 0.85, 0.88, 1], 1.0, 0.15),
    mat('Grille', [0.03, 0.03, 0.035, 1], 0.3, 0.5),
    mat('Lights', [0.95, 0.95, 0.92, 1], 0.1, 0.1, emissive=[0.9, 0.9, 0.85]),
    mat('TailLights', [0.6, 0.02, 0.02, 1], 0.1, 0.2, emissive=[0.45, 0.0, 0.0]),
    mat('Underbody', [0.05, 0.05, 0.05, 1], 0.0, 0.9),
]

# ---------------------------------------------------------------- vector maths
def sub(a, b): return (a[0] - b[0], a[1] - b[1], a[2] - b[2])
def add(a, b): return (a[0] + b[0], a[1] + b[1], a[2] + b[2])
def mul(a, s): return (a[0] * s, a[1] * s, a[2] * s)
def cross(a, b): return (a[1] * b[2] - a[2] * b[1], a[2] * b[0] - a[0] * b[2], a[0] * b[1] - a[1] * b[0])
def norm(a):
    l = math.sqrt(a[0] ** 2 + a[1] ** 2 + a[2] ** 2)
    return (a[0] / l, a[1] / l, a[2] / l) if l > 1e-12 else (0.0, 1.0, 0.0)
def lerp(a, b, t): return a + (b - a) * t
def smooth(t):
    t = max(0.0, min(1.0, t))
    return t * t * (3 - 2 * t)


class Mesh:
    def __init__(self):
        self.pos, self.nrm, self.idx = [], [], []

    def grid(self, rows, wrap_u=False, wrap_v=False):
        """Smooth skin through a grid of points: rows[i][j]. wrap_v closes each row into a loop."""
        n, m = len(rows), len(rows[0])
        base = len(self.pos)
        acc = [[(0.0, 0.0, 0.0)] * m for _ in range(n)]
        quads = []
        for i in range(n if wrap_u else n - 1):
            for j in range(m if wrap_v else m - 1):
                a, b = (i, j), ((i + 1) % n, j)
                c, d = ((i + 1) % n, (j + 1) % m), (i, (j + 1) % m)
                quads.append((a, b, c, d))
                pa, pb, pc, pd = (rows[q[0]][q[1]] for q in (a, b, c, d))
                fn = cross(sub(pc, pa), sub(pd, pb))      # area-weighted face normal
                for q in (a, b, c, d):
                    acc[q[0]][q[1]] = add(acc[q[0]][q[1]], fn)
        for i in range(n):
            for j in range(m):
                self.pos.append(rows[i][j])
                self.nrm.append(norm(acc[i][j]))
        at = lambda q: base + q[0] * m + q[1]
        for a, b, c, d in quads:
            self.idx += [at(a), at(b), at(c), at(a), at(c), at(d)]

    def poly(self, pts):
        """Flat convex polygon (fan from its centre)."""
        c = mul((sum(p[0] for p in pts), sum(p[1] for p in pts), sum(p[2] for p in pts)), 1.0 / len(pts))
        fn = (0.0, 0.0, 0.0)
        for k in range(len(pts)):
            fn = add(fn, cross(sub(pts[k], c), sub(pts[(k + 1) % len(pts)], c)))
        fn = norm(fn)
        base = len(self.pos)
        self.pos.append(c); self.nrm.append(fn)
        for p in pts:
            self.pos.append(p); self.nrm.append(fn)
        for k in range(len(pts)):
            self.idx += [base, base + 1 + k, base + 1 + (k + 1) % len(pts)]

    def obox(self, origin, ex, ey, ez):
        """Box centred on origin with half-axis vectors ex, ey, ez (flat shaded)."""
        corners = {}
        for sx in (-1, 1):
            for sy in (-1, 1):
                for sz in (-1, 1):
                    corners[(sx, sy, sz)] = add(add(add(origin, mul(ex, sx)), mul(ey, sy)), mul(ez, sz))
        faces = [((1, -1, -1), (1, 1, -1), (1, 1, 1), (1, -1, 1)), ((-1, -1, 1), (-1, 1, 1), (-1, 1, -1), (-1, -1, -1)),
                 ((-1, 1, -1), (-1, 1, 1), (1, 1, 1), (1, 1, -1)), ((-1, -1, 1), (-1, -1, -1), (1, -1, -1), (1, -1, 1)),
                 ((-1, -1, 1), (1, -1, 1), (1, 1, 1), (-1, 1, 1)), ((1, -1, -1), (-1, -1, -1), (-1, 1, -1), (1, 1, -1))]
        for f in faces:
            self.poly([corners[k] for k in f])

    def box(self, x0, x1, y0, y1, z0, z1):
        self.obox(((x0 + x1) / 2, (y0 + y1) / 2, (z0 + z1) / 2), ((x1 - x0) / 2, 0, 0), (0, (y1 - y0) / 2, 0), (0, 0, (z1 - z0) / 2))


MESHES = {m['name']: Mesh() for m in MATERIALS}
def M(name): return MESHES[name]

# ---------------------------------------------------------------- body shape
def body_halfwidth(x):
    """Plan view: full width in the middle, rounded corners front and rear."""
    w = W0 - 0.012
    for axle in (FA, RA):                                # flared wheel arches, slimmer doors
        w += 0.014 * math.exp(-((x - axle) / 0.42) ** 2)
    if x > XF - 0.36:
        w *= 1 - 0.14 * ((x - (XF - 0.36)) / 0.36) ** 2.2
    if x < XR + 0.26:
        w *= 1 - 0.10 * (((XR + 0.26) - x) / 0.26) ** 2
    return w

def body_top(x):
    """Bonnet at the front, beltline (bottom of the side windows) along the cabin."""
    if x >= COWL_X:
        t = (x - COWL_X) / (XF - COWL_X)
        y = 1.175 - 0.135 * t ** 1.5
        y -= 0.035 * smooth((x - (XF - 0.10)) / 0.10)      # round over the front edge
        return y
    y = 1.175 + 0.055 * (COWL_X - x) / (COWL_X - REAR_X)     # high beltline, rising towards the back
    if x < REAR_X:
        y = 1.23 - 0.03 * ((REAR_X - x) / (REAR_X - XR)) ** 2
    return y

def arch_height(dx):
    """Square-ish RAV4 wheel arch: height of the opening at distance dx from the axle."""
    a = 0.49
    if abs(dx) >= a:
        return 0.0
    return WHEEL_R + 0.45 * (1 - (abs(dx) / a) ** 4) ** 0.25

def body_bottom(x):
    y = 0.30
    if x > FA + 0.45:
        y = 0.30 + 0.08 * smooth((x - (FA + 0.45)) / (XF - FA - 0.45))
    if x < RA - 0.45:
        y = 0.31 + 0.10 * smooth(((RA - 0.45) - x) / ((RA - 0.45) - XR))
    return max(y, arch_height(x - FA), arch_height(x - RA))

def corner(cz, cy, r, a0, a1, steps):
    return [(cz + r * math.cos(math.radians(lerp(a0, a1, k / steps))), cy + r * math.sin(math.radians(lerp(a0, a1, k / steps)))) for k in range(steps + 1)]

def body_profile(x, closed):
    """Cross-section (z, y) of the body at position x, going round from top-left to top-right."""
    W, yt, yb = body_halfwidth(x), body_top(x), body_bottom(x)
    rs = 0.06 if x > XF - 0.30 else (0.10 if x > COWL_X else 0.075)   # shoulder radius
    rb = 0.07                                                          # lower corner radius
    rs = min(rs, (yt - yb) * 0.45); rb = min(rb, (yt - yb) * 0.40)
    Wt = W - 0.035                                                     # tumblehome
    left = corner(-Wt + rs, yt - rs, rs, 90, 180, 5)                    # shoulder
    ym = lerp(yb + rb, yt - rs, 0.55)
    left += [(-W - 0.004, ym)]                                          # slight bulge in the flank
    left += corner(-W + rb, yb + rb, rb, 180, 270, 4)                   # lower corner
    bottom = [(-0.45, yb), (0.0, yb), (0.45, yb)]
    right = [(-z, y) for z, y in reversed(left)]
    pts = left + bottom + right
    if closed:
        crown = 0.012
        pts += [(0.45, yt + crown * 0.7), (0.0, yt + crown), (-0.45, yt + crown * 0.7)]
    return [(x, y, z) for z, y in pts]

def body_surface_z(x, y):
    """How far out (z) the body side is at height y (for placing handles, mirrors…)."""
    pts = body_profile(x, False)
    side = [(p[2], p[1]) for p in pts if p[2] < 0]
    best = None
    for (z0, y0), (z1, y1) in zip(side, side[1:]):
        if min(y0, y1) <= y <= max(y0, y1) and y0 != y1:
            z = z0 + (z1 - z0) * (y - y0) / (y1 - y0)
            best = z if best is None else min(best, z)
    return -best if best is not None else body_halfwidth(x)

def stations(x0, x1, step):
    n = max(2, int(round(abs(x1 - x0) / step)) + 1)
    return [lerp(x0, x1, k / (n - 1)) for k in range(n)]

def build_body():
    paint = M('Paint')
    # Bonnet section and tailgate section are closed tubes; the cabin is open on top
    # so the interior can be seen through the windows.
    for x0, x1, closed in ((XR, REAR_X, True), (REAR_X, COWL_X, False), (COWL_X, XF, True)):
        rows = [body_profile(x, closed) for x in stations(x0, x1, 0.02)]
        paint.grid(rows, wrap_v=closed)
        if closed:
            for row in (rows[0], rows[-1]):
                paint.poly(row)                     # flat end faces (front fascia / tailgate)

    # Black wheel-well liners
    for axle in (FA, RA):
        rows = []
        for x in stations(axle - 0.485, axle + 0.485, 0.02):
            y = max(body_bottom(x), 0.31) - 0.006
            w = body_halfwidth(x) + 0.004
            rows.append([(x, y, -w), (x, y, -0.35), (x, y, 0.35), (x, y, w)])
        M('Underbody').grid(rows)

def gh_top(x):
    """Underside of the roof line: windscreen, roof, rear window."""
    if x > GLASS_TOP_F:
        t = (x - GLASS_TOP_F) / (GLASS_FRONT - GLASS_TOP_F)
        return lerp(ROOF_Y, body_top(GLASS_FRONT), t ** 1.15)
    if x < GLASS_TOP_R:
        t = (GLASS_TOP_R - x) / (GLASS_TOP_R - GLASS_REAR)
        return lerp(ROOF_Y, body_top(GLASS_REAR), t ** 1.1)
    return ROOF_Y + 0.008 * math.sin(math.pi * (x - GLASS_TOP_R) / (GLASS_TOP_F - GLASS_TOP_R))

def gh_halfwidths(x):
    yb, yt = body_top(x) - 0.004, gh_top(x)
    h = max(0.0, yt - yb)
    wb = body_halfwidth(x) - 0.045
    wr = wb - (wb - 0.70) * min(1.0, h / 0.45)
    return yb, yt, wb, wr

def build_glasshouse():
    rows = []
    for x in stations(GLASS_FRONT, GLASS_REAR, 0.015):
        yb, yt, wb, wr = gh_halfwidths(x)
        h = max(yt - yb, 1e-4)
        e = min(0.04, h * 0.3)
        prof = [(-wb, yb), (-(wr + 0.025 * (e / 0.04)), yt - e), (-wr, yt), (-0.35, yt + 0.004), (0.0, yt + 0.006),
                (0.35, yt + 0.004), (wr, yt), (wr + 0.025 * (e / 0.04), yt - e), (wb, yb)]
        rows.append([(x, y, z) for z, y in prof])
    M('Glass').grid(rows)

    # Body-coloured rear pillars (D-pillars), like the real car
    for s in (-1, 1):
        rows = []
        for v in range(7):
            tv = v / 6
            yb_d = body_top(-1.70) + 0.005
            y = lerp(yb_d, ROOF_Y - 0.015, tv)
            xa = lerp(-1.66, -1.80, tv)                       # front edge leans back
            # rear edge follows the rear window line
            xb = GLASS_TOP_R - (GLASS_TOP_R - GLASS_REAR) * (1 - (y - body_top(GLASS_REAR)) / (ROOF_Y - body_top(GLASS_REAR))) ** (1 / 1.1) - 0.02
            row = []
            for u in range(7):
                x = lerp(xa, xb, u / 6)
                yb_, yt_, wb, wr = gh_halfwidths(x)
                f = 0 if yt_ - yb_ < 1e-4 else max(0.0, min(1.0, (y - yb_) / (yt_ - yb_)))
                z = lerp(wb, wr, f) + 0.012
                row.append((x, y, s * z))
            rows.append(row)
        M('Paint').grid(rows)

def rounded_rect(cz, cy, hw, hh, r, steps=3):
    pts = corner(cz + hw - r, cy + hh - r, r, 0, 90, steps) + corner(cz - hw + r, cy + hh - r, r, 90, 180, steps) \
        + corner(cz - hw + r, cy - hh + r, r, 180, 270, steps) + corner(cz + hw - r, cy - hh + r, r, 270, 360, steps)
    return pts

def build_roof():
    rows = []
    xs = stations(GLASS_TOP_F + 0.06, GLASS_TOP_R - 0.13, 0.03)
    for x in xs:
        edge = min(x - xs[-1], xs[0] - x)
        th = 0.025 + 0.03 * smooth(edge / 0.12)            # thinner at the ends = rounded edges
        hw = 0.725 - 0.03 * (1 - smooth(edge / 0.15))
        cy = ROOF_Y - 0.008 + th / 2
        rows.append([(x, y, z) for z, y in rounded_rect(0, cy, hw, th / 2, min(0.02, th / 2 - 0.001))])
    M('Roof').grid(rows, wrap_v=True)
    M('Roof').poly(rows[0]); M('Roof').poly(rows[-1])

    # Black roof rails with two cross bars
    top = ROOF_Y + 0.05
    for s in (-1, 1):
        z = s * 0.60
        rows = [[(x, y, z + dz) for dz, y in rounded_rect(0, top + 0.035, 0.022, 0.016, 0.012)] for x in stations(0.04, -1.80, 0.05)]
        M('Grille').grid(rows, wrap_v=True)
        for x in (0.02, -0.88, -1.78):
            M('Grille').box(x - 0.05, x + 0.05, top - 0.01, top + 0.03, z - 0.018, z + 0.018)
    for x in (-0.30, -1.30):
        M('Grille').box(x - 0.025, x + 0.025, top + 0.05, top + 0.068, -0.60, 0.60)

# ---------------------------------------------------------------- front and rear
def fascia(x, pts_zy, name, mirror=True, dx=0.0):
    M(name).poly([(x + dx, y, z) for z, y in pts_zy])
    if mirror:
        M(name).poly([(x + dx, y, -z) for z, y in reversed(pts_zy)])

def side_ribbon(name, x0, x1, y0, y1, out=0.004):
    """Strip that hugs the body side between heights y0..y1 (both sides)."""
    for s in (-1, 1):
        rows = []
        for x in stations(x0, x1, 0.01):
            rows.append([(x, y0, s * (body_surface_z(x, y0) + out)), (x, y1, s * (body_surface_z(x, y1) + out))])
        M(name).grid(rows)

def build_front():
    xf = XF + 0.003
    # Upper black band with the badge, between the headlights
    fascia(xf, [(-0.50, 0.925), (0.50, 0.925), (0.50, 0.868), (-0.50, 0.868)], 'Grille', mirror=False)
    M('Trim').poly([(xf + 0.002, 0.896 + 0.026 * math.sin(a), 0.045 * math.cos(a)) for a in [k * math.pi / 8 for k in range(16)]])
    # Slim headlights with a black lower housing
    fascia(xf, [(0.50, 0.925), (0.70, 0.93), (0.72, 0.900), (0.52, 0.868)], 'Lights')
    fascia(xf, [(0.53, 0.866), (0.71, 0.896), (0.70, 0.80), (0.62, 0.80)], 'Grille')
    side_ribbon('Lights', XF - 0.20, XF - 0.01, 0.885, 0.915)
    # Big hexagonal lower grille
    fascia(xf, [(-0.40, 0.815), (0.40, 0.815), (0.50, 0.75), (0.48, 0.52), (0.38, 0.47), (-0.38, 0.47), (-0.48, 0.52), (-0.50, 0.75)], 'Grille', mirror=False)
    for k in range(5):                                       # grille bars
        y = 0.54 + k * 0.055
        M('Underbody').poly([(xf + 0.002, y, -0.44), (xf + 0.002, y, 0.44), (xf + 0.002, y + 0.012, 0.44), (xf + 0.002, y + 0.012, -0.44)])
    # Silver skid plate and black lower lip
    fascia(xf, [(-0.56, 0.455), (0.56, 0.455), (0.60, 0.40), (-0.60, 0.40)], 'Trim', mirror=False, dx=0.001)
    fascia(xf, [(0.62, 0.50), (0.74, 0.52), (0.74, 0.40), (0.62, 0.40)], 'Underbody')
    # Mirrors (black), on the doors just behind the windscreen
    for s in (-1, 1):
        x, y = 0.82, 1.235
        zb = body_surface_z(x, 1.15)
        M('Grille').obox((x, y, s * (zb + 0.13)), (0.085, 0, 0.012 * s), (0, 0.055, 0), (0.02, 0, 0.085 * s))
        M('Grille').box(x - 0.04, x + 0.06, 1.15, 1.20, s * zb - 0.02 if s > 0 else -zb - 0.07, s * zb + 0.07 if s > 0 else -zb + 0.02)

def build_rear():
    xr = XR - 0.003
    # Tail lights wrapping round the corners, joined by a black strip
    fascia(xr, [(0.44, 1.135), (0.78, 1.135), (0.80, 1.07), (0.48, 1.08)], 'TailLights')
    fascia(xr, [(-0.44, 1.13), (0.44, 1.13), (0.44, 1.085), (-0.44, 1.085)], 'Grille', mirror=False)
    side_ribbon('TailLights', XR + 0.01, XR + 0.17, 1.075, 1.135)
    # Number plate recess, black lower bumper, silver skid plate
    fascia(xr, [(-0.26, 0.84), (0.26, 0.84), (0.26, 0.69), (-0.26, 0.69)], 'Grille', mirror=False)
    fascia(xr, [(-0.78, 0.53), (0.78, 0.53), (0.76, 0.42), (-0.76, 0.42)], 'Underbody', mirror=False)
    fascia(xr, [(-0.45, 0.48), (0.45, 0.48), (0.42, 0.435), (-0.42, 0.435)], 'Trim', mirror=False, dx=-0.002)

# ---------------------------------------------------------------- sides
def build_sides():
    # Chunky black wheel-arch cladding
    for axle in (FA, RA):
        for s in (-1, 1):
            rows = []
            for dx in stations(-0.50, 0.50, 0.02):
                x = axle + dx
                yi = max(arch_height(dx), 0.30)
                ang = math.atan2(yi - WHEEL_R, dx)
                xo, yo = x + 0.075 * math.cos(ang), yi + 0.075 * math.sin(ang)
                if yi <= 0.30 + 1e-6:
                    xo, yo = x + (0.075 if dx > 0 else -0.075), 0.30
                zo = body_halfwidth(x) + 0.014
                zi = body_halfwidth(x) - 0.04
                rows.append([(x, yi, s * zi), (x, yi, s * zo), (xo, yo, s * zo), (xo, yo, s * zi)])
            M('Underbody').grid(rows)
    # Black sills between the arches and at the bumper corners
    for x0, x1 in ((RA + 0.48, FA - 0.48), (FA + 0.48, XF - 0.12), (XR + 0.10, RA - 0.48)):
        for s in (-1, 1):
            rows = []
            for x in stations(x0, x1, 0.04):
                W = body_halfwidth(x)
                yb = body_bottom(x)
                prof = [(W - 0.07, yb - 0.005), (W + 0.012, yb + 0.01), (W + 0.012, yb + 0.12), (W - 0.02, yb + 0.14)]
                rows.append([(x, y, s * z) for z, y in prof])
            M('Underbody').grid(rows)
    # Door handles
    for x in (0.25, -0.72):
        for s in (-1, 1):
            z = body_surface_z(x, 1.10)
            M('Trim').box(x - 0.08, x + 0.08, 1.088, 1.112, s * z - 0.01 if s > 0 else -z - 0.016, s * z + 0.016 if s > 0 else -z + 0.01)

# ---------------------------------------------------------------- wheels
def revolve(mesh, profile, centre, side, segs=48):
    """Spin a (radius, w) profile around the wheel axle (z). side = +1 right wheels, -1 left."""
    cx, cy, cz = centre
    rows = []
    for k in range(segs):
        a = 2 * math.pi * k / segs
        rows.append([(cx + r * math.cos(a), cy + r * math.sin(a), cz + side * w) for r, w in profile])
    mesh.grid(rows, wrap_u=True)

def build_wheels():
    tyre = [(0.24, -0.105), (0.30, -0.116), (0.335, -0.113), (0.352, -0.10), (0.359, -0.07), (0.361, 0.0),
            (0.359, 0.07), (0.352, 0.10), (0.335, 0.113), (0.30, 0.116), (0.24, 0.105)]
    for ax in (FA, RA):
        for s in (-1, 1):
            c = (ax, WHEEL_R, s * TRACK_Z)
            revolve(M('Tyres'), tyre, c, s)
            revolve(M('Underbody'), [(0.0, 0.03), (0.236, 0.03)], c, s, 24)            # dark wheel barrel
            revolve(M('Rims'), [(0.205, 0.088), (0.238, 0.098), (0.238, 0.06)], c, s)  # rim lip
            revolve(M('Rims'), [(0.0, 0.102), (0.055, 0.101), (0.07, 0.09), (0.07, 0.05)], c, s, 24)  # hub
            for k in range(6):                                                         # six spokes
                a = 2 * math.pi * k / 6 + 0.26
                d = (math.cos(a), math.sin(a), 0.0)
                t = (-math.sin(a), math.cos(a), 0.0)
                mid = add(c, add(mul(d, 0.137), (0, 0, s * 0.082)))
                M('Rims').obox(mid, mul(d, 0.072), mul(t, 0.026), (0, 0, 0.014))

# ---------------------------------------------------------------- interior
def build_interior():
    I, S = M('Interior'), M('Seats')
    I.box(-2.10, 0.92, 0.40, 0.44, -0.84, 0.84)                       # floor
    I.box(0.55, 0.97, 0.75, 1.165, -0.84, 0.84)                       # dashboard
    I.box(-0.35, 0.60, 0.44, 0.68, -0.11, 0.11)                       # centre console
    for s in (-1, 1):                                                 # door cards hide the inside of the body
        I.box(-1.98, 0.92, 0.45, 1.17, s * 0.80 - 0.015, s * 0.80 + 0.015)
    # Steering wheel (left-hand drive)
    c, R, r = (0.50, 1.06, -0.38), 0.185, 0.02
    tilt = math.radians(25)
    ax = (math.cos(tilt), math.sin(tilt), 0.0)                        # wheel faces the driver
    u, v = (0.0, 0.0, 1.0), norm(cross(ax, (0.0, 0.0, 1.0)))
    rows = []
    for i in range(36):
        a = 2 * math.pi * i / 36
        ring = add(c, add(mul(u, R * math.cos(a)), mul(v, R * math.sin(a))))
        radial = norm(sub(ring, c))
        rows.append([add(ring, add(mul(radial, r * math.cos(b)), mul(ax, r * math.sin(b)))) for b in [2 * math.pi * j / 10 for j in range(10)]])
    I.grid(rows, wrap_u=True, wrap_v=True)
    I.obox(add(c, mul(ax, 0.12)), mul(ax, 0.12), (0, 0, 0.03), mul(v, 0.03))
    # Seats
    def seat(x, z, width):
        S.box(x - 0.24, x + 0.24, 0.55, 0.68, z - width / 2, z + width / 2)                     # cushion
        recline = math.radians(14)
        back_dir = (-math.sin(recline), math.cos(recline), 0.0)
        base = (x - 0.27, 0.66, z)
        S.obox(add(base, mul(back_dir, 0.32)), mul(back_dir, 0.32), (math.cos(recline) * 0.06, math.sin(recline) * 0.06, 0), (0, 0, width / 2))
        return add(base, mul(back_dir, 0.68))
    for z in (-0.38, 0.38):
        h = seat(0.05, z, 0.50)
        S.box(h[0] - 0.05, h[0] + 0.05, h[1], h[1] + 0.17, z - 0.13, z + 0.13)              # headrest
    h = seat(-0.85, 0.0, 1.40)
    for z in (-0.52, 0.0, 0.52):
        S.box(h[0] - 0.05, h[0] + 0.05, h[1] - 0.04, h[1] + 0.12, z - 0.12, z + 0.12)

def build_underbody():
    M('Underbody').box(-2.15, 2.15, 0.27, 0.30, -0.80, 0.80)

# ---------------------------------------------------------------- glb writer
def write_glb(path):
    gltf = {'asset': {'version': '2.0', 'generator': 'Car Joint showroom generator (RAV4)'},
            'scene': 0, 'scenes': [{'nodes': []}], 'nodes': [], 'meshes': [], 'materials': [],
            'accessors': [], 'bufferViews': []}
    binary = bytearray()

    def view(data, target):
        while len(binary) % 4:
            binary.append(0)
        off = len(binary)
        binary.extend(data)
        gltf['bufferViews'].append({'buffer': 0, 'byteOffset': off, 'byteLength': len(data), 'target': target})
        return len(gltf['bufferViews']) - 1

    for mi, m in enumerate(MATERIALS):
        gltf['materials'].append(m)
        mesh = MESHES[m['name']]
        if not mesh.idx:
            continue
        pos = b''.join(struct.pack('<3f', *p) for p in mesh.pos)
        nrm = b''.join(struct.pack('<3f', *n) for n in mesh.nrm)
        big = len(mesh.pos) > 65535
        ind = struct.pack('<%d%s' % (len(mesh.idx), 'I' if big else 'H'), *mesh.idx)
        mins = [min(p[k] for p in mesh.pos) for k in range(3)]
        maxs = [max(p[k] for p in mesh.pos) for k in range(3)]
        acc = gltf['accessors']
        acc.append({'bufferView': view(pos, 34962), 'componentType': 5126, 'count': len(mesh.pos), 'type': 'VEC3', 'min': mins, 'max': maxs})
        acc.append({'bufferView': view(nrm, 34962), 'componentType': 5126, 'count': len(mesh.nrm), 'type': 'VEC3'})
        acc.append({'bufferView': view(ind, 34963), 'componentType': 5125 if big else 5123, 'count': len(mesh.idx), 'type': 'SCALAR'})
        n = len(acc)
        gltf['meshes'].append({'name': m['name'], 'primitives': [{'attributes': {'POSITION': n - 3, 'NORMAL': n - 2}, 'indices': n - 1, 'material': mi}]})
        gltf['nodes'].append({'name': m['name'], 'mesh': len(gltf['meshes']) - 1})
        gltf['scenes'][0]['nodes'].append(len(gltf['nodes']) - 1)

    while len(binary) % 4:
        binary.append(0)
    gltf['buffers'] = [{'byteLength': len(binary)}]
    js = json.dumps(gltf, separators=(',', ':')).encode()
    js += b' ' * ((4 - len(js) % 4) % 4)
    total = 12 + 8 + len(js) + 8 + len(binary)
    with open(path, 'wb') as f:
        f.write(struct.pack('<4sII', b'glTF', 2, total))
        f.write(struct.pack('<I4s', len(js), b'JSON')); f.write(js)
        f.write(struct.pack('<I4s', len(binary), b'BIN\x00')); f.write(binary)
    return total


if __name__ == '__main__':
    build_body()
    build_glasshouse()
    build_roof()
    build_front()
    build_rear()
    build_sides()
    build_wheels()
    build_interior()
    build_underbody()
    size = write_glb(os.path.normpath(OUT))
    verts = sum(len(m.pos) for m in MESHES.values())
    tris = sum(len(m.idx) for m in MESHES.values()) // 3
    print('Wrote %s (%d KB, %d vertices, %d triangles)' % (os.path.normpath(OUT), size // 1024, verts, tris))
