import * as React from "react"

import { cn } from "@/lib/utils"

/*
 * A panel: a flat ground-2 card with a line border that holds its title
 * and actions, with the content on paper set inside it.
 */
function InsetCard({ className, ...props }: React.ComponentProps<"section">) {
  return (
    <section
      data-slot="inset-card"
      className={cn(
        "bg-tint border-line flex flex-col gap-1 rounded-panel border p-1",
        className
      )}
      {...props}
    />
  )
}

function InsetCardHeader({ className, ...props }: React.ComponentProps<"div">) {
  return (
    <div
      data-slot="inset-card-header"
      className={cn(
        "flex flex-col gap-3 px-3 pt-2.5 pb-2 sm:flex-row sm:items-start sm:justify-between sm:gap-4",
        className
      )}
      {...props}
    />
  )
}

function InsetCardTitle({
  className,
  as: Comp = "h2",
  ...props
}: React.ComponentProps<"h2"> & { as?: "h2" | "h3" }) {
  return (
    <Comp
      data-slot="inset-card-title"
      className={cn("text-sm font-medium text-foreground", className)}
      {...props}
    />
  )
}

function InsetCardDescription({
  className,
  ...props
}: React.ComponentProps<"p">) {
  return (
    <p
      data-slot="inset-card-description"
      className={cn("text-muted-foreground mt-0.5 text-[13px] leading-5", className)}
      {...props}
    />
  )
}

function InsetCardBody({ className, ...props }: React.ComponentProps<"div">) {
  return (
    <div
      data-slot="inset-card-body"
      className={cn("bg-card border-line rounded-card border", className)}
      {...props}
    />
  )
}

/** A list of rows inside the white card, split by fine lines. */
function InsetCardList({ className, ...props }: React.ComponentProps<"ul">) {
  return (
    <ul
      data-slot="inset-card-list"
      className={cn(
        "bg-card border-line divide-border divide-y rounded-card border",
        className
      )}
      {...props}
    />
  )
}

export {
  InsetCard,
  InsetCardBody,
  InsetCardDescription,
  InsetCardHeader,
  InsetCardList,
  InsetCardTitle,
}
