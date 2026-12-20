# Translate Directorist Pricing Plans with WPML

Activate Directorist, Pricing Plans with the multilingual hooks, WPML Multilingual CMS, WPML String Translation, and Directorist WPML Integration.

1. Translate the directory type in WPML. Assign the plan to one version of the directory type. An eligible package applies to the entire directory translation group.
2. Open or save the plan in the Pricing Plans admin editor to register its content. In **WPML → String Translation**, look for the **Directorist Pricing Plans** domain and the keys starting with `plan.<plan ID>.`.
3. Translate the plan title, description, price labels, billing interval, and visible feature text. Keep `{price}` exactly once in a `price_format` translation. Pricing Plans replaces it with the plan's formatted amount and currency.
4. Open the pricing page or Add Listing in a translated language. Check that the plan appears under the corresponding directory and that translated values appear wherever a screen displays those fields. Individual fields use the original text until a translation is available.

A listing translation copies the Pricing Plans assignment from its source. The listing and all qualifying translations count together as one package slot. Package ownership and eligibility still apply to each listing.
