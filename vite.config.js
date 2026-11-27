import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import { readdirSync, statSync } from 'fs';
import { networkInterfaces } from 'os';
const path = require("path")

const getAllFiles = function(dirPath, arrayOfFiles) {
    let files = readdirSync(dirPath)

    arrayOfFiles = arrayOfFiles || []

    files.forEach(function(file) {
        if (statSync(dirPath + "/" + file).isDirectory()) {
            arrayOfFiles = getAllFiles(dirPath + "/" + file, arrayOfFiles)
        } else {
            arrayOfFiles.push(path.join(__dirname, dirPath, "/", file))
        }
    })

    return arrayOfFiles
}

// The address other devices on the network reach this machine on, which the hot file hands to their browsers
const lanAddress = Object.values(networkInterfaces()).flat()
    .find((net) => net && net.family === 'IPv4' && !net.internal && net.address.startsWith('192.168.'))?.address ?? 'localhost'

const css_files = getAllFiles("./resources/css/")
const ts_files = getAllFiles("./resources/ts/")

export default defineConfig({
    server: {
        host: true,
        origin: `http://${lanAddress}:5173`,
        // The page is served from another port, and the plugin only allows localhost by default
        cors: {
            origin: [
                /^https?:\/\/(?:(?:[^:]+\.)?localhost|127\.0\.0\.\d+|\[::1\])(?::\d+)?$/,
                /^https?:\/\/192\.168\.\d+\.\d+(?::\d+)?$/,
            ],
        },
    },
    plugins: [
        laravel({
            input: [
                ...css_files,
                ...ts_files,
            ],
            refresh: true,
        }),
    ],
});
