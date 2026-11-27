import { Slot } from "@radix-ui/react-slot"
import { cva, type VariantProps } from "class-variance-authority"
import * as React from "react"

import { cn } from "@/lib/utils"

/*
 * Quiet, squared buttons, flat on the page: the primary is an ink fill.
 * Other actions are paper with a line border ("outline"), a ground-2 fill
 * ("secondary") or bare ("ghost"). A destructive action is a plain button
 * whose confirmation says what happens, never red. 38 px tall by default,
 * 32 px small and 44 px large, the size for touch on person-facing pages.
 * Every button squeezes slightly when pressed (app.css stills it for
 * reduced motion).
 */
const buttonVariants = cva(
  "inline-flex shrink-0 cursor-pointer items-center justify-center gap-2 whitespace-nowrap rounded-md text-[15px] font-medium tracking-[-0.01em] select-none transition-[background-color,color,box-shadow,transform] duration-150 ease-out-quint active:scale-[0.97] data-[state=open]:active:scale-100 disabled:pointer-events-none disabled:cursor-not-allowed disabled:opacity-55 [&_svg]:pointer-events-none [&_svg:not([class*='size-'])]:size-4 [&_svg]:shrink-0 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring aria-invalid:outline-destructive",
  {
    variants: {
      variant: {
        default:
          "bg-primary text-primary-foreground hover:bg-primary-hover",
        destructive:
          "border border-line bg-raised text-foreground hover:bg-accent",
        outline:
          "border border-line bg-raised text-foreground hover:bg-accent",
        secondary:
          "bg-secondary text-secondary-foreground hover:bg-secondary-hover",
        ghost: "text-foreground hover:bg-accent",
        link: "text-link underline-offset-4 hover:underline active:scale-100",
      },
      size: {
        default: "h-9.5 px-3.5 has-[>svg]:px-3",
        sm: "h-8 px-3 text-sm has-[>svg]:px-2.5",
        lg: "h-11 px-5 has-[>svg]:px-4",
        icon: "size-9.5",
      },
    },
    defaultVariants: {
      variant: "default",
      size: "default",
    },
  }
)

function Button({
  className,
  variant,
  size,
  asChild = false,
  ...props
}: React.ComponentProps<"button"> &
  VariantProps<typeof buttonVariants> & {
    asChild?: boolean
  }) {
  const Comp = asChild ? Slot : "button"

  return (
    <Comp
      data-slot="button"
      className={cn(buttonVariants({ variant, size, className }))}
      {...props}
    />
  )
}

export { Button, buttonVariants }
