import { Slot } from "@radix-ui/react-slot"
import { cva, type VariantProps } from "class-variance-authority"
import * as React from "react"

import { cn } from "@/lib/utils"

/*
 * Status tags: small pills that always say what they mean in words. A plain
 * tag has a line border and muted text; an "on" tag (the default, for what
 * is current, verified or switched on) drops the border for the wash and
 * link-blue text. The wash sits on paper, so the text keeps 4.5:1 on any
 * surface (tests/Unit/TokenContrastTest.php).
 */
const badgeVariants = cva(
  "inline-flex items-center justify-center rounded-full border px-[9px] py-0.5 text-xs font-medium w-fit whitespace-nowrap shrink-0 [&>svg]:size-3 gap-1 [&>svg]:pointer-events-none focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring transition-[color,box-shadow] overflow-hidden",
  {
    variants: {
      variant: {
        default:
          "border-transparent bg-paper bg-[linear-gradient(var(--wash),var(--wash))] text-link",
        secondary: "border-line text-muted-foreground",
        outline: "border-line text-muted-foreground",
        success:
          "border-transparent inset-ring bg-emerald-50 text-emerald-700 inset-ring-emerald-600/20 dark:bg-emerald-400/10 dark:text-emerald-300 dark:inset-ring-emerald-400/20",
        warning:
          "border-transparent inset-ring bg-amber-50 text-amber-800 inset-ring-amber-600/25 dark:bg-amber-400/10 dark:text-amber-300 dark:inset-ring-amber-400/20",
        destructive:
          "border-transparent inset-ring bg-red-50 text-red-700 inset-ring-red-600/15 dark:bg-red-400/10 dark:text-red-300 dark:inset-ring-red-400/20",
      },
    },
    defaultVariants: {
      variant: "default",
    },
  }
)

function Badge({
  className,
  variant,
  asChild = false,
  ...props
}: React.ComponentProps<"span"> &
  VariantProps<typeof badgeVariants> & { asChild?: boolean }) {
  const Comp = asChild ? Slot : "span"

  return (
    <Comp
      data-slot="badge"
      className={cn(badgeVariants({ variant }), className)}
      {...props}
    />
  )
}

export { Badge, badgeVariants }
