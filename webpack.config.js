import Encore from "@symfony/webpack-encore";

Encore
    .addEntry("app", "./assets/js/app.js")
    // The styles of Dropzone come first, the ones of the bundle override them
    .addStyleEntry("css", [
        "./node_modules/dropzone/dist/basic.css",
        "./node_modules/dropzone/dist/dropzone.css",
        "./assets/css/app.scss",
    ])
    .setOutputPath("./src/Resources/public/entityfile")
    .setPublicPath("/")
    .setManifestKeyPrefix("bundles/entityfile")
    .cleanupOutputBeforeBuild()
    .enableSassLoader()
    // The compiled files are versioned with their source maps, to be able to review what is shipped
    .enableSourceMaps(true)
    .enableVersioning(false)
    .disableSingleRuntimeChunk()
    .addRule({
        test: /\.html$/,
        exclude: /node_modules/,
        use: {loader: "html-loader"},
    });

export default await Encore.getWebpackConfig();
