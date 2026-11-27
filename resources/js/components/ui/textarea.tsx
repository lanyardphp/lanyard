import * as React from "react"

import { cn } from "@/lib/utils"

/* The input's twin for longer text, such as a reason. */
function Textarea({ className, ...props }: React.ComponentProps<"textarea">) {
  return (
    <textarea
      data-slot="textarea"
      className={cn(
        "bg-field border border-input placeholder:text-muted-foreground/70 flex field-sizing-content min-h-20 w-full min-w-0 rounded-md px-3 py-2 text-base disabled:pointer-events-none disabled:cursor-not-allowed disabled:opacity-50 md:text-sm",
        "focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring",
        "aria-invalid:ring-destructive aria-invalid:ring-1 aria-invalid:focus-visible:ring-2",
        className
      )}
      {...props}
    />
  )
}

export { Textarea }
