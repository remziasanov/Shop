{{-- BN-72: the variants chosen on the page of a bundle, sent with a plain form of it. --}}
<template x-for="(variantId, productId) in $store.bundleChoice.values" :key="productId">
    <input type="hidden" :name="'choice[' + productId + ']'" :value="variantId">
</template>
