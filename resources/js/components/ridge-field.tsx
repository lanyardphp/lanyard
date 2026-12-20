/** Ten arches, radius 250 to 610, the logo's ridges extended into a field. */
const radii = Array.from({ length: 10 }, (_, i) => 250 + i * 40);

/**
 * The ridge field behind the sign-in card: static round-capped strokes in
 * the ridge colour, fading out towards the edges. Decoration only.
 */
export default function RidgeField() {
    return (
        <svg
            data-slot="ridge-field"
            aria-hidden="true"
            viewBox="0 0 1360 900"
            preserveAspectRatio="xMidYMid slice"
            fill="none"
            strokeWidth={5}
            strokeLinecap="round"
            className="pointer-events-none absolute inset-0 size-full [mask-image:radial-gradient(ellipse_50%_60%_at_50%_48%,#000_35%,transparent_80%)] stroke-ridge"
        >
            {radii.map((r) => (
                <path
                    key={r}
                    d={`M${680 - r} 980V470A${r} ${r} 0 0 1 ${680 + r} 470V980`}
                />
            ))}
        </svg>
    );
}
