import type { SVGAttributes } from 'react';

/**
 * Lanyard's mark, the three-ridge cut drawn for 24 to 40 px: the ridges in
 * the current text colour, the second one lit in Signal Blue.
 */
export default function AppLogoIcon(props: SVGAttributes<SVGElement>) {
    return (
        <svg
            {...props}
            viewBox="0 0 64 64"
            xmlns="http://www.w3.org/2000/svg"
            aria-hidden="true"
        >
            <g
                fill="none"
                stroke="currentColor"
                strokeWidth="3.5"
                strokeLinecap="round"
                strokeLinejoin="round"
            >
                <path d="M27 46V32A5 5 0 0 1 37 32V41" />
                <path
                    className="stroke-signal"
                    d="M19.5 54V32A12.5 12.5 0 0 1 44.5 32V50"
                />
                <path d="M12 58L12 44.46M12 33.18L12 32A20 20 0 0 1 43.73 15.8M49.62 22.54A20 20 0 0 1 52 32L52 56" />
            </g>
        </svg>
    );
}
