import type { Component } from "vue"

interface NavItem {
  label: string
  href: string
  icon?: string | Component
  badge?: string | number
  visible?: boolean | (() => boolean)
  external?: boolean
}

interface NavGroup {
  label?: string
  items: NavItem[]
}

interface BreadcrumbItem {
  label: string
  href?: string
  icon?: string
}

export type { BreadcrumbItem, NavGroup, NavItem }
