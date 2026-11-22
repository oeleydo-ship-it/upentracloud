import type { SVGAttributes } from 'react';

/** Upentra mark: three stations on a signal line, the last one lit. */
export default function AppLogoIcon(props: SVGAttributes<SVGElement>) {
    return (
        <svg
            {...props}
            viewBox="0 0 32 32"
            xmlns="http://www.w3.org/2000/svg"
            aria-hidden="true"
        >
            <rect
                x="4"
                y="15"
                width="24"
                height="2"
                rx="1"
                fill="currentColor"
                opacity="0.55"
            />
            <circle cx="6" cy="16" r="3.5" fill="currentColor" />
            <circle cx="16" cy="16" r="3.5" fill="currentColor" />
            <circle
                cx="26"
                cy="16"
                r="4.5"
                fill="#1E8A5A"
                stroke="currentColor"
                strokeWidth="1.5"
            />
        </svg>
    );
}
