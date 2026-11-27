import * as React from "react"

import { cn } from "@/lib/utils"

/*
 * A paper field with a border at 3:1 (--input, the field line), flat, that
 * shows keyboard focus as a Signal Blue outline, as buttons and links do.
 * A refused field (aria-invalid) gets a 2 px ink edge, never red.
 */
function Input({ className, type, ...props }: React.ComponentProps<"input">) {
  return (
    <input
      type={type}
      data-slot="input"
      className={cn(
        "bg-field border border-input file:text-foreground placeholder:text-muted-foreground/70 selection:bg-primary selection:text-primary-foreground flex h-9 w-full min-w-0 rounded-md px-3 py-1 text-base file:inline-flex file:h-7 file:border-0 file:bg-transparent file:text-sm file:font-medium disabled:pointer-events-none disabled:cursor-not-allowed disabled:opacity-50 md:text-sm",
        "focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring",
        "aria-invalid:border-foreground aria-invalid:ring-1 aria-invalid:ring-foreground",
        className
      )}
      {...props}
    />
  )
}

export { Input }
